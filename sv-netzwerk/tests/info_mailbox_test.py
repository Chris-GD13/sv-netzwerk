from pathlib import Path
import base64

source = Path(__file__).parent.parent / 'public/intern/api/info-mailbox-worker.php'
worker = source.read_text(encoding='utf-8').split("<<<'PYTHON'\n", 1)[1].split('\nPYTHON;', 1)[0]
fixture = {'__name__': 'worker_test'}
exec(compile(worker, str(source), 'exec'), fixture)
execute = fixture['execute']

class Mailbox:
    capabilities = ('MOVE',)

    def list(self):
        return 'OK', [rb'(\HasNoChildren) "/" INBOX', rb'(\Sent) "/" "Sent Items"', rb'(\Drafts) "/" Drafts', rb'(\Trash) "/" Trash',
                      rb'(\HasChildren) "/" "INBOX/Versicherungen"',
                      rb'(\HasNoChildren) "/" "INBOX/Versicherungen/R+V &AMQ-"',
                      rb'(\Noselect) "/" "Platzhalter"',
                      (rb'(\HasNoChildren) NIL {11}', b'Sonder&-box')]

    def select(self, folder, readonly):
        assert folder in ('"INBOX"', '"Drafts"', '"INBOX/Versicherungen/R+V &AMQ-"')
        return 'OK', [b'2']

    def response(self, code):
        assert code == 'UIDVALIDITY'
        return code, [b'901']

    def uid(self, action, *args):
        if action == 'SEARCH':
            return 'OK', [b'4 9']
        if action == 'FETCH' and args[1] == '(RFC822.SIZE)':
            return 'OK', [b'1 (UID 9 RFC822.SIZE 500)']
        if action == 'FETCH':
            header = b'Subject: Test\r\nFrom: Person <sender@example.org>\r\n'
            if args[0] == b'4,9':
                return 'OK', [(b'1 (UID 4 FLAGS (\\Seen)', header), (b'2 (UID 9 FLAGS ()', header)]
            return 'OK', [(b'2 (UID 9 FLAGS ()', header + b'Content-Type: text/html\r\n\r\n<p>Hi<br>there</p><script>hidden</script>')]
        assert action == 'MOVE' and args == ('9', '"Trash"')
        return 'OK', []

    def append(self, folder, flags, date, data):
        assert folder == '"Sent Items"' and flags == '(\\Seen)' and data == b'test'
        return 'OK', []

conn = Mailbox()
data = execute(conn, {'action':'list','folder':'inbox','page':0})
assert data['validity'] == '901' and [entry['uid'] for entry in data['messages']] == ['9','4']
assert data['messages'][0]['reply'] == 'sender@example.org'
folder_id = next(key for key, label in data['folderLabels'].items() if label == 'Posteingang / Versicherungen / R+V Ä')
assert folder_id.startswith('f-') and len(folder_id) == 66
assert 'Sonder&box' in data['folderLabels'].values()
assert 'Platzhalter' not in data['folderLabels'].values()
custom = execute(conn, {'action':'list','folder':folder_id,'page':0})
assert custom['folder'] == folder_id and custom['validity'] == '901'
removed = execute(conn, {'action':'list','folder':'f-' + '0' * 64,'page':4})
assert removed['folder'] == 'inbox' and removed['page'] == 0
data = execute(conn, {'action':'read','folder':'inbox','validity':'901','uid':'9'})
assert data['message']['body'] == 'Hi\nthere'
assert execute(conn, {'action':'move','folder':'inbox','validity':'901','uid':'9','target':'trash'}) == {}
assert execute(conn, {'action':'append','folder':'sent','mime':base64.b64encode(b'test').decode()}) == {}
try:
    execute(conn, {'action':'read','folder':'inbox','validity':'902','uid':'9'})
except ValueError:
    pass
else:
    raise AssertionError('stale message reference accepted')
print('info_mailbox_test: passed')
