<?php
declare(strict_types=1);

function infoMailboxWorker(): string
{
    return <<<'PYTHON'
import base64
import email
import email.policy
import hashlib
import imaplib
import json
import re
import ssl
import sys
from email.utils import getaddresses, parseaddr
from html.parser import HTMLParser

ADDRESS = 'info@sv-netzwerk.eu'
LIMIT = 36_000_000
HEADER_FIELDS = 'FROM TO CC REPLY-TO SUBJECT DATE MESSAGE-ID'
FOLDER_NAMES = {
    'sent': {'sent', 'sent items', 'gesendet', 'gesendete elemente'},
    'drafts': {'drafts', 'entwürfe'},
    'trash': {'trash', 'deleted items', 'papierkorb', 'gelöschte elemente'},
    'archive': {'archive', 'archiv'}
}

def accepted(result):
    status, data = result
    if status != 'OK':
        raise ValueError('IONOS hat den Postfachvorgang nicht bestätigt.')
    return data

def quoted(value):
    return '"' + value.replace('\\', '\\\\').replace('"', '\\"') + '"'

def folder_label(name, delimiter):
    def decode(match):
        if not match[1]:
            return '&'
        try:
            code = match[1].replace(',', '/')
            return base64.b64decode(code + '=' * (-len(code) % 4), validate=True).decode('utf-16-be')
        except (ValueError, UnicodeError):
            return match[0]

    segments = name.split(delimiter) if delimiter else [name]
    if len(segments) > 1 and segments[0].lower() == 'inbox':
        segments[0] = 'Posteingang'
    return ' / '.join(re.sub(r'&([A-Za-z0-9+,]*)-', decode, part) for part in segments)

def folders(conn):
    records = {}
    aliases = {}
    for raw in accepted(conn.list()):
        row = raw[0] if isinstance(raw, tuple) else raw
        match = re.fullmatch(rb'\(([^)]*)\) (NIL|"(?:\\.|[^"\\])*") (.*)', row or b'')
        if not match:
            continue
        flags = match[1].lower().split()
        if b'\\noselect' in flags or b'\\nonexistent' in flags:
            continue
        delimiter = match[2][1:-1] if match[2] != b'NIL' else b''
        delimiter = re.sub(rb'\\(["\\])', rb'\1', delimiter).decode('ascii', 'replace')
        name = match[3]
        if isinstance(raw, tuple) and re.fullmatch(rb'\{\d+\}', name):
            name = raw[1]
        elif name.startswith(b'"') and name.endswith(b'"'):
            name = re.sub(rb'\\(["\\])', rb'\1', name[1:-1])
        if not name or not name.isascii() or any(char < 32 or char == 127 for char in name):
            continue
        path = name.decode('ascii')
        if path.lower() == 'inbox':
            continue
        label = folder_label(path, delimiter)
        records[path] = label
        parts = path.split(delimiter) if delimiter else [path]
        for key, names in FOLDER_NAMES.items():
            priority = 2 if ('\\' + key).encode('ascii') in flags else 0
            is_root = len(parts) == 1 or len(parts) == 2 and parts[0].lower() == 'inbox'
            if not priority and is_root and folder_label(parts[-1], '').lower() in names:
                priority = 1
            if priority > aliases.get(key, (0, ''))[0]:
                aliases[key] = (priority, path)

    paths = {'inbox': 'INBOX'}
    paths.update((key, path) for key, (_, path) in aliases.items())
    labels = {}
    assigned = set(paths.values())
    for path, label in sorted(records.items(), key=lambda entry: entry[1].casefold()):
        if path not in assigned:
            key = 'f-' + hashlib.sha256(path.encode('ascii')).hexdigest()
            paths[key] = path
            labels[key] = label
    return paths, labels

def select(conn, folder, readonly=True):
    accepted(conn.select(quoted(folder), readonly=readonly))
    data = conn.response('UIDVALIDITY')[1]
    if not data or not data[-1] or not data[-1].isdigit():
        raise ValueError('Die Ordnerkennung konnte nicht gelesen werden.')
    return data[-1].decode('ascii')

def header(message, name, size=600):
    try:
        return str(message.get(name, ''))[:size]
    except (ValueError, TypeError, IndexError):
        return ''

def decode_message(raw):
    return email.message_from_bytes(raw, policy=email.policy.default)

def metadata(message, uid, seen):
    return dict(uid=uid, seen=seen, subject=header(message, 'subject'),
                sender=header(message, 'from'), date=header(message, 'date', 125),
                to=header(message, 'to', 1500), cc=header(message, 'cc', 1500),
                reply=parseaddr(header(message, 'reply-to') or header(message, 'from'))[1],
                recipients=[address for _, address in getaddresses([header(message, 'to', 1500)]) if address],
                copies=[address for _, address in getaddresses([header(message, 'cc', 1500)]) if address],
                messageId=header(message, 'message-id', 254))

def records(data):
    for record in data:
        if isinstance(record, tuple):
            match = re.search(rb'\bUID ([0-9]+)', record[0])
            if match:
                yield match[1].decode('ascii'), b'\\Seen' in imaplib.ParseFlags(record[0]), record[1]

class MailText(HTMLParser):
    def __init__(self):
        super().__init__()
        self.parts = []
        self.hidden = 0

    def handle_starttag(self, tag, attrs):
        if tag in ('style', 'script', 'head'):
            self.hidden += 1
        if not self.hidden and tag in ('br', 'p', 'div', 'li', 'blockquote', 'tr'):
            self.parts.append('\n')

    def handle_endtag(self, tag):
        if tag in ('style', 'script', 'head') and self.hidden:
            self.hidden -= 1
        if not self.hidden and tag in ('p', 'div', 'li', 'blockquote', 'tr'):
            self.parts.append('\n')

    def handle_data(self, data):
        if not self.hidden:
            self.parts.append(data)

def body_text(message):
    part = message.get_body(preferencelist=('plain', 'html'))
    if part is None:
        return ''
    value = part.get_payload(decode=True) or b''
    try:
        value = value.decode(part.get_content_charset() or 'utf-8', errors='replace')
    except LookupError:
        value = value.decode('utf-8', errors='replace')
    if part.get_content_type() == 'text/html':
        parser = MailText()
        parser.feed(value)
        value = ''.join(parser.parts)
    return value.strip()[:160000]

def message_of(conn, uid):
    sizes = accepted(conn.uid('FETCH', uid, '(RFC822.SIZE)'))
    size = re.search(rb'\bRFC822.SIZE (\d+)', b' '.join(x for x in sizes if isinstance(x, bytes)))
    if not size:
        raise ValueError('Die Nachricht ist in diesem Ordner nicht mehr vorhanden.')
    if int(size[1]) > LIMIT:
        raise ValueError('Diese Nachricht ist für die Portalansicht zu groß. Sie ist im IONOS-Webmail verfügbar.')
    for _, seen, raw in records(accepted(conn.uid('FETCH', uid, '(UID FLAGS BODY.PEEK[])'))):
        return decode_message(raw), seen
    raise ValueError('Die Nachricht ist in diesem Ordner nicht mehr vorhanden.')

def attachments(message):
    return [part for part in message.walk()
            if not part.is_multipart() and header(part, 'content-id').strip('<>') != 'sv-netzwerk-logo'
            and (part.get_filename() or part.get_content_disposition() == 'attachment')]

def matched_uids(conn, query=None, include_deleted=False):
    if query is None:
        result = conn.uid('SEARCH', None, 'ALL' if include_deleted else 'UNDELETED')
    elif query.isascii():
        result = conn.uid('SEARCH', None, 'UNDELETED', 'TEXT', quoted(query))
    else:
        conn.literal = query.encode('utf-8')
        result = conn.uid('SEARCH', 'CHARSET', 'UTF-8', 'UNDELETED', 'TEXT')
    data = accepted(result)
    return sorted(set(re.findall(rb'\d+', data[0] or b'')), key=int)

def list_messages(conn, uids):
    if not uids:
        return []
    fields = '(UID FLAGS BODY.PEEK[HEADER.FIELDS (' + HEADER_FIELDS + ')])'
    return [metadata(decode_message(raw), uid, seen) for uid, seen, raw in
            records(accepted(conn.uid('FETCH', b','.join(uids), fields)))]

def search_mail(conn, available, labels, req):
    page = req['page']
    start = page * 35
    end = start + 35
    messages = []
    failed = []
    total = 0
    for key, path in available.items():
        try:
            validity = select(conn, path)
            uids = matched_uids(conn, req['query'])
            first = max(0, start - total)
            last = max(0, end - total)
            if first < last:
                batch = list_messages(conn, uids[::-1][first:last])
                batch.sort(key=lambda message: int(message['uid']), reverse=True)
                messages.extend(message | {'folder': key, 'validity': validity} for message in batch)
            total += len(uids)
        except (ValueError, imaplib.IMAP4.error, OSError):
            failed.append(key)
    if len(failed) == len(available):
        raise ValueError('Die Suche war in keinem Ordner möglich.')
    return {'folders': list(available), 'folderLabels': labels, 'page': page, 'total': total,
            'messages': messages, 'failedFolders': failed, 'more': total > end}

def empty_trash(conn, available, req):
    path = available.get('trash')
    if not path:
        raise ValueError('Der IONOS-Papierkorb ist nicht verfügbar.')
    preview = req['action'] == 'trash_preview'
    validity = select(conn, path, readonly=preview)
    uids = matched_uids(conn, include_deleted=True)
    snapshot = hashlib.sha256(path.encode('ascii') + b':' + validity.encode('ascii') + b':' + b','.join(uids)).hexdigest()
    supported = 'UIDPLUS' in conn.capabilities or 'IMAP4REV2' in conn.capabilities
    if preview:
        return {'count': len(uids), 'snapshot': snapshot, 'canPurge': supported}
    if not supported:
        raise ValueError('IONOS unterstützt das gezielte endgültige Löschen für dieses Postfach nicht.')
    if req['snapshot'] != snapshot:
        raise ValueError('Der Papierkorb hat sich geändert. Bitte nochmals prüfen und bestätigen.')
    for start in range(0, len(uids), 150):
        batch = b','.join(uids[start:start + 150])
        accepted(conn.uid('STORE', batch, '+FLAGS.SILENT', '(\\Deleted)'))
        accepted(conn.uid('EXPUNGE', batch))
    return {'removed': len(uids)}

def recipient_suggestions(conn, available, query):
    folder = available.get('sent')
    if not folder:
        return {'recipients': []}
    select(conn, folder)
    # Work from sent headers only. Blind copies never enter the shared suggestions.
    if query.isascii():
        term = quoted(query)
        result = conn.uid('SEARCH', None, 'UNDELETED', '(OR TO ' + term + ' CC ' + term + ')')
    else:
        result = None
    uids = ((accepted(result)[0] or b'').split() if result else matched_uids(conn, query))[-100:]
    found = {}
    if uids:
        fields = '(UID FLAGS BODY.PEEK[HEADER.FIELDS (TO CC)])'
        for _, _, raw in reversed(list(records(accepted(conn.uid('FETCH', b','.join(uids), fields))))):
            msg = decode_message(raw)
            for name, address in getaddresses([header(msg, 'to', 3000), header(msg, 'cc', 3000)]):
                if address and query.casefold() in (name + ' ' + address).casefold():
                    found.setdefault(address.casefold(), {'address': address, 'name': name})
    return {'recipients': list(found.values())[:12]}


def execute(conn, req):
    available, labels = folders(conn)
    action = req['action']
    if action == 'recipients':
        return recipient_suggestions(conn, available, req['query'])
    if action == 'search':
        return search_mail(conn, available, labels, req)
    if action in ('trash_preview', 'trash_empty'):
        return empty_trash(conn, available, req)
    if action == 'append':
        folder = req['folder']
        if folder not in ('sent', 'drafts') or folder not in available:
            raise ValueError('Der IONOS-Ordner ist nicht eingerichtet.')
        flags = '(\\Seen)' if folder == 'sent' else '(\\Draft \\Seen)'
        accepted(conn.append(quoted(available[folder]), flags, None, base64.b64decode(req['mime'], validate=True)))
        return {}
    if action == 'folders':
        return {'folders': list(available)}
    key = req['folder']
    if action == 'list' and key not in available:
        key = 'inbox'
    folder = available.get(key)
    if not folder:
        raise ValueError('Dieser IONOS-Ordner ist nicht verfügbar.')
    writable = action in ('seen', 'move')
    validity = select(conn, folder, readonly=not writable)
    if action == 'list':
        uids = matched_uids(conn)
        page = req['page'] if key == req['folder'] else 0
        end = max(0, len(uids) - page * 35)
        visible = uids[max(0, end - 35):end]
        messages = list_messages(conn, visible)
        messages.sort(key=lambda item: int(item['uid']), reverse=True)
        return {'folders': list(available), 'folderLabels': labels, 'folder': key, 'page': page,
                'messages': messages, 'validity': validity, 'more': end > 35}
    if req['validity'] != validity:
        raise ValueError('Der Ordner wurde neu aufgebaut. Bitte die Nachrichtenliste aktualisieren.')
    uid = req['uid']
    if action == 'seen':
        mode = '+FLAGS.SILENT' if req['seen'] else '-FLAGS.SILENT'
        accepted(conn.uid('STORE', uid, mode, '(\\Seen)'))
        return {}
    if action == 'move':
        target = available.get(req['target'])
        if not target or target == folder:
            raise ValueError('Bitte einen anderen verfügbaren Ordner wählen.')
        if 'MOVE' not in conn.capabilities:
            raise ValueError('IONOS unterstützt das direkte Verschieben für dieses Postfach nicht.')
        accepted(conn.uid('MOVE', uid, quoted(target)))
        return {}
    message, seen = message_of(conn, uid)
    files = attachments(message)
    if action == 'attachment':
        index = req['index']
        if index >= len(files):
            raise ValueError('Der Anhang ist nicht verfügbar.')
        part = files[index]
        return {'name': part.get_filename() or 'Anhang',
                'bytes': base64.b64encode(part.get_payload(decode=True) or b'').decode('ascii')}
    return {'message': metadata(message, uid, seen) | {
        'body': body_text(message),
        'blindCopies': [address for _, address in getaddresses([header(message, 'bcc', 1500)]) if address] if key == 'drafts' else [],
        'attachments': [{'index': i, 'name': part.get_filename() or 'Anhang'} for i, part in enumerate(files)]
    }}

def main():
    req = json.load(sys.stdin)
    try:
        with imaplib.IMAP4_SSL('imap.ionos.de', 993, ssl_context=ssl.create_default_context(), timeout=12) as conn:
            conn.login(ADDRESS, req.pop('password'))
            return execute(conn, req)
    except ValueError as exc:
        return {'error': str(exc)}
    except (imaplib.IMAP4.error, OSError):
        return {'error': 'Das Postfach ist bei IONOS gerade nicht erreichbar. Bitte Verbindung und Zugang prüfen.'}
    except Exception:
        return {'error': 'Die Nachricht konnte nicht verarbeitet werden.'}

if __name__ == '__main__':
    print(json.dumps(main()))
PYTHON;
}
