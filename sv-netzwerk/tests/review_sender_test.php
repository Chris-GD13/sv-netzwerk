<?php
declare(strict_types=1);
require_once __DIR__.'/../public/intern/api/document-review-core.php';
require_once __DIR__.'/../public/intern/api/standalone-mail-core.php';
function senderFunction(string $file,string $name):void {
    $source=file_get_contents($file);$start=strpos($source,'function '.$name.'(');$next=strpos($source,'\nfunction ',$start+1);
    // All selected helpers are self-contained and followed by another function.
    if($next===false)$next=strpos($source,"\nfunction ",$start+1);
    eval(substr($source,$start,$next-$start));
}
senderFunction(__DIR__.'/../public/intern/api/kva-release.php','krSenderProfile');
senderFunction(__DIR__.'/../public/intern/api/outlook-case-mail.php','omProfile');
senderFunction(__DIR__.'/../public/intern/api/kva-release.php','krFmt');
senderFunction(__DIR__.'/../public/intern/api/kva-release.php','krDraftBody');
foreach ([['Christian Wächter','cw'],['Marc Schütt','ms'],['Holger Roth','hr'],['Susanne Wächter','ws']] as [$name,$local]) {
    $email=$local.'@sv-schuett.eu';$user=['email'=>$email,'full_name'=>'SV Büro Marc Schütt e.K. '.$name];
    $kva=krSenderProfile($user);$review=drReviewSender($kva);$mail=omProfile($user);
    if($kva['email']!==$email||$review['email']!==$email||$review['mailbox']!==$email||$mail['sender']!==$email)throw new RuntimeException('Sender differs between invoice, offer, KVA or technical mail for '.$name);
    if($kva['name']!==$name||$mail['sender_name']!==$name)throw new RuntimeException('Office name overrides actual mailbox identity');
}
$draft=krDraftBody(['quote_number'=>'TEST-17','net'=>1000,'gross'=>1190,'sender_name'=>'Christian Wächter']);
if(!str_contains($draft,reviewSignature('Christian Wächter'))||str_contains($draft,'SV-Büro Marc Schütt'))throw new RuntimeException('KVA signature differs from invoice and offer');
echo "Rechnung, Angebot, KVA und technische Mail verwenden je Profil das verbundene Konto.\n";

$text = "Guten Tag,\n\nHier ist die Freigabe.";
$signature = "Mit freundlichen Grüßen\n".reviewSignature('Christian Wächter');
$legacy = str_replace("Grüßen\n", "Grüßen\n\n", $signature);
$expected = $text."\n\n".$signature;
if (standaloneMailText($text) !== $expected || standaloneMailText($text."\r\n\r\n".$legacy."\n\n".$signature) !== $expected) {
    throw new RuntimeException('Die Freigabe-Mail muss genau eine Signatur enthalten.');
}
$custom = $text."\n\nViele Grüße\nMax Muster";
if (standaloneMailText($custom) !== $custom) throw new RuntimeException('Eine eigene Signatur wurde überschrieben.');

$file = tmpfile();
$mime = tmpfile();
$bytes = str_repeat("Beleg\x00\xff", 12000);
fwrite($file, $bytes);
$formatted = "Guten Tag,\r\n\r\n<Freigabe> & Rückfrage\r\n \r\nFeldstraße 108\r\n58791 Werdohl";
portal2MailMime($mime, 'Freigabe KVA', $formatted, ['first@example.invalid'], [], [
    ['name'=>'Angebot über 1.000 €.pdf', 'path'=>stream_get_meta_data($file)['uri']],
]);
rewind($mime);
$message = stream_get_contents($mime);
if (!str_starts_with($message, "From: SV-Netzwerk <info@sv-netzwerk.eu>\r\nTo: first@example.invalid\r\n")
    || preg_match('/^Bcc:/mi', $message) || substr_count($message, 'Content-ID: <sv-netzwerk-logo>') !== 1
    || !str_contains($message, chunk_split(base64_encode($bytes), 76, "\r\n"))
    || !str_contains($message, rawurlencode('Angebot über 1.000 €.pdf'))) {
    throw new RuntimeException('MIME-Absender, Logo oder Originalanhang entsprechen nicht den Versanddaten.');
}
fclose($mime);
fclose($file);
$html = portal2MailHtml($formatted, 'cid:sv-netzwerk-logo');
if (substr_count($html, '<p style="margin:0 0 16px;') !== 3
    || !str_contains($html, 'src="cid:sv-netzwerk-logo"')
    || !str_contains($html, '&lt;Freigabe&gt; &amp; Rückfrage')
    || !str_contains($html, "Feldstraße 108<br>\n58791 Werdohl")
    || !str_contains($message, chunk_split(base64_encode($html), 76, "\r\n"))) {
    throw new RuntimeException('Versand muss Logo, Absatzabstände und Zeilen im Adressblock bewahren.');
}
echo "E-Mail ohne Fall verwendet den IONOS-Absender, eine Signatur und unveränderte Anhänge.\n";

$mime = tmpfile();
$pdf = "%PDF-1.6\n\xff\x00";
portal2MailMime($mime, 'Angebot', 'Angebotstext', ['first@example.invalid', 'second@example.invalid'], [], [
    ['name'=>'Angebot.pdf', 'bytes'=>$pdf],
], '92cf585d-28ed-429f-806c-87d2adc93cdc');
$offer = stream_get_contents($mime, -1, 0);
fclose($mime);
if (!str_starts_with($offer, "From: SV-Netzwerk <info@sv-netzwerk.eu>\r\nTo: first@example.invalid,\r\n second@example.invalid\r\n")
    || !str_contains($offer, 'Message-ID: <'.hash('sha256','92cf585d-28ed-429f-806c-87d2adc93cdc').'@sv-netzwerk.eu>')
    || !str_contains($offer, 'Content-Type: application/pdf')
    || !str_contains($offer, base64_encode($pdf))) {
    throw new RuntimeException('Angebote müssen den Portal-2.0-Absender und die Original-PDFs verwenden.');
}
