<?php
/**
 * bin/send_terms_notice.php: one-time email to workspace owners about the
 * new terms. Run by hand on the server. It works against the app that is
 * already installed, so nothing has to be deployed first.
 *
 *   php send_terms_notice.php --date=2027-01-15                      trial run, sends nothing
 *   php send_terms_notice.php --date=2027-01-15 --list               trial run, also shows who
 *   php send_terms_notice.php --date=2027-01-15 --test=me@example.com   one copy to you
 *   php send_terms_notice.php --date=2027-01-15 --send               the real send, asks first
 *
 * Options:
 *   --date=YYYY-MM-DD   the day the new terms start (required, must be in the future)
 *   --skip=a@x,b@y      addresses to leave out
 *   --retry=a@x         try these again although an earlier run wasn't sure about them
 *   --max=500           most emails in any 24 hours (default 500, highest 900)
 *   --pause=10          seconds between emails (default 10)
 *   --app=/path         where the app is installed (default /var/www/aiserve)
 *
 * Keep it in a folder of its own outside the website, like /root/terms-notice.
 *
 * Who gets it: every active owner (role super_admin) of an active workspace,
 * once per address, one email per person. Who was sent is kept in
 * terms-notice-record.jsonl beside this file. A second run skips them.
 *
 * Exit codes: 0 fine, 1 stopped before sending, 2 some emails didn't go.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Command line only.\n");
}

function stop(string $why): never
{
    fwrite(STDERR, $why . "\n");
    exit(1);
}

// -------------------- Options --------------------
$known = ['date', 'test', 'skip', 'retry', 'max', 'pause', 'app', 'send', 'list'];
$opt = [];
foreach (array_slice($argv, 1) as $arg) {
    if (!preg_match('/^--([a-z]+)(?:=(.*))?$/s', $arg, $m) || !in_array($m[1], $known, true)) {
        stop("I don't know the option \"$arg\". Nothing was sent.");
    }
    $flag = in_array($m[1], ['send', 'list'], true);
    if ($flag === isset($m[2])) {
        stop($flag ? "--{$m[1]} takes no value. Nothing was sent." : "--{$m[1]} needs a value, like --{$m[1]}=... Nothing was sent.");
    }
    if (isset($opt[$m[1]])) stop("--{$m[1]} is there twice. Nothing was sent.");
    $opt[$m[1]] = $m[2] ?? true;
}
if (isset($opt['send'], $opt['test'])) stop('Use --test or --send, not both. Nothing was sent.');

$app = rtrim((string)($opt['app'] ?? '/var/www/aiserve'), '/');
if (!is_file($app . '/inc/email.php')) stop("I can't find the app in $app. Nothing was sent.");
require_once $app . '/inc/email.php';   // also loads the database settings and helpers

if (!isset($opt['date'])) {
    stop("Add the day the new terms start, like --date=2027-01-15. Nothing was sent.");
}
$start = DateTimeImmutable::createFromFormat('!Y-m-d', (string)$opt['date']);
if (!$start || $start->format('Y-m-d') !== $opt['date']) {
    stop('The date has to be a real day written like 2027-01-15. Nothing was sent.');
}
$days = (int)(new DateTimeImmutable('today'))->diff($start)->format('%r%a');
if ($days < 1) stop('The date has to be after today. Nothing was sent.');
$dateText = $start->format('j F Y');

$number = function (string $key, int $default, int $min, int $max) use ($opt): int {
    if (!isset($opt[$key])) return $default;
    if (!ctype_digit((string)$opt[$key]) || (int)$opt[$key] < $min || (int)$opt[$key] > $max) {
        stop("--$key has to be a number from $min to $max. Nothing was sent.");
    }
    return (int)$opt[$key];
};
$max   = $number('max', 500, 1, 900);
$pause = $number('pause', 10, 0, 600);

$addresses = function (string $key) use ($opt): array {
    $out = [];
    foreach (array_filter(array_map('trim', explode(',', (string)($opt[$key] ?? '')))) as $a) {
        if (!filter_var($a, FILTER_VALIDATE_EMAIL)) stop("--$key has something that isn't an email address: $a. Nothing was sent.");
        $out[strtolower($a)] = true;
    }
    return $out;
};
$skip  = $addresses('skip');
$retry = $addresses('retry');

// -------------------- The notice --------------------
$company = trim(platform_setting('operator_legal_name', ''));
$contact = trim(platform_setting('operator_email', ''));
if ($company === '' || !filter_var($contact, FILTER_VALIDATE_EMAIL)) {
    stop('Business info has no company name or contact email. Nothing was sent.');
}
$host    = parse_url(APP_BASE_URL, PHP_URL_HOST) ?: 'inbox.aiserve.my';
$appName = APP_NAME;
$subject = "Changes to our terms and privacy policy on $dateText";
$text = <<<TXT
Hi,

On $dateText we are updating the Terms of Service, Privacy Policy, Disclaimer and Refund & Cancellation Policy for $appName. The main changes are about AI.

• Automatic replies: your workspace administrator chooses when the AI may reply by itself: never, only to the first message of a new chat, or to every message until a team member is assigned. With the last two, replies go to your customers without a person checking them first.

• Automated chat flows: in flows such as taking orders by chat, the AI can also ask your customer a question by itself, whichever choice is made above.

• AI providers: when AI is on, chat text is sent to Anthropic (Claude) or OpenAI (ChatGPT), whichever your administrator chooses. It may be processed and stored outside Malaysia. The Privacy Policy lists what is sent for each feature.

AI features stay off until your administrator turns them on. To check your settings, open AI assistant, then When AI replies.

From $dateText, the full wording will be at https://$host/terms.php and https://$host/privacy.php

Questions? Write to $contact.

$company
TXT;

// -------------------- Mail settings (never the password) --------------------
$from   = mail_from_config();
$viaApp = mail_smtp_configured();
$login  = trim((string)platform_setting('smtp_user', ''));
$sendOne = function (string $to, string $subjectLine) use ($from, $contact, $text): bool {
    $headers = [
        'From: ' . sprintf('%s <%s>', $from['name'], $from['address']),
        'Reply-To: ' . $contact,
        'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . substr(strrchr($from['address'], '@'), 1) . '>',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=utf-8',
        'Content-Transfer-Encoding: base64',
    ];
    return mail_smtp_send($from, $to, '=?UTF-8?B?' . base64_encode($subjectLine) . '?=',
        rtrim(chunk_split(base64_encode(str_replace("\n", "\r\n", $text)))), $headers);
};

// Is the mail server there at all? Asked before each email, so a server that
// is down counts as "refused" and never as "not sure".
$reachable = function (): bool {
    $h = trim((string)platform_setting('smtp_host', ''));
    if (strtolower(trim((string)platform_setting('smtp_secure', 'ssl'))) === 'ssl') $h = 'ssl://' . $h;
    $fp = @stream_socket_client($h . ':' . (int)platform_setting('smtp_port', '465'), $no, $str, 8);
    if (!$fp) return false;
    fclose($fp);
    return true;
};

// -------------------- Who gets it --------------------
try {
    $rows = aiserve_db()->query(
        "SELECT u.email, c.status AS c_status, u.status AS u_status, c.id AS cid
         FROM users u JOIN companies c ON c.id = u.company_id
         WHERE u.role = 'super_admin' ORDER BY u.id"
    )->fetchAll();
} catch (Throwable $e) {
    stop("I couldn't read the owners from the database. Nothing was sent.");
}
$people = $spaces = $bad = [];
$inactive = 0;
$skipped  = [];
foreach ($rows as $r) {
    $address = trim((string)$r['email']);
    $key = strtolower($address);
    if ($r['c_status'] !== 'active' || $r['u_status'] !== 'active') { $inactive++; continue; }
    if (!filter_var($address, FILTER_VALIDATE_EMAIL)) { $bad[] = (int)$r['cid']; continue; }
    if (isset($skip[$key])) { $skipped[$key] = true; continue; }
    $people[$key] ??= $address;
    $spaces[(int)$r['cid']] = true;
}

// -------------------- Who was already sent --------------------
$recordFile = __DIR__ . '/terms-notice-record.jsonl';
$fh = null;
if (isset($opt['send'])) {
    // The record holds addresses, so it must never sit where the website can serve it.
    if (str_starts_with(__DIR__ . '/', (realpath($app) ?: $app) . '/')) {
        stop('Copy this file to a folder outside the website first, like /root/terms-notice. Nothing was sent.');
    }
    // Lock before reading, so two runs can never work from the same list.
    umask(0077);
    $fh = @fopen($recordFile, 'ab');
    if (!$fh) stop("I can't write the record file $recordFile. Nothing was sent.");
    if (!flock($fh, LOCK_EX | LOCK_NB)) stop('Another run is still going. Nothing was sent.');
}
$record = $dates = [];
$last24 = 0;
if (is_file($recordFile)) {
    foreach (file($recordFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $r = json_decode($line, true);
        // A line cut off by a crash can only be the last one written.
        if (!is_array($r) || !isset($r['to'], $r['state'], $r['at'], $r['date'])) continue;
        $record[$r['to']] = $r['state'];
        if ($r['state'] !== 'failed') $dates[$r['date']] = true;
        if ($r['state'] === 'sending' && $r['at'] > time() - 86400) $last24++;
    }
}
$sent   = array_filter($record, fn($s) => $s === 'sent');
$unsure = array_diff_key(array_filter($record, fn($s) => $s === 'sending' || $s === 'unsure'), $retry);
$todo   = array_diff_key($people, $sent, $unsure);

// -------------------- Show the plan --------------------
$mode = isset($opt['send']) ? 'REAL SEND' : (isset($opt['test']) ? 'TEST COPY' : 'TRIAL RUN, nothing is sent');
echo "=== $mode ===\n\n";
echo "New terms start: $dateText ($days " . ($days === 1 ? 'day' : 'days') . " from today)\n";
echo "Owners to email: " . count($todo) . " (one email each), in " . count($spaces) . " active workspaces\n";
if ($sent)     echo "Already sent, skipped: " . count($sent) . "\n";
if ($unsure)   echo "Started but not confirmed, skipped: " . count($unsure) . " (see the record file)\n";
if ($skipped)  echo "Left out by --skip: " . count($skipped) . "\n";
if ($inactive) echo "Inactive owners or workspaces, not included: $inactive\n";
if ($bad)      echo "Owners with an unusable address, not included: " . count($bad) . " (workspace " . implode(', ', array_unique($bad)) . ")\n";
echo "From: {$from['name']} <{$from['address']}>\n";
echo "Replies go to: $contact\n";
echo "Mail server: " . ($viaApp ? platform_setting('smtp_host', '') . ($login !== '' ? " as $login" : '') : 'not set') . "\n";
echo "Pace: one every $pause seconds, at most $max in 24 hours\n";
echo "Record file: $recordFile\n\n";
if (isset($opt['list'])) {
    echo "Owners:\n";
    foreach ($todo as $a) echo "  $a\n";
    echo "\n";
}
echo "Subject: $subject\n\n$text\n\n";

if (!isset($opt['send']) && !isset($opt['test'])) {
    echo "=== That was a trial run. Nothing was sent. ===\n";
    exit(0);
}
if (!$viaApp) {
    stop('The app has no mail server set. Fill it in under Platform admin, Mail settings. Nothing was sent.');
}

// -------------------- One test copy --------------------
if (isset($opt['test'])) {
    $to = trim((string)$opt['test']);
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) stop("--test needs one email address. Nothing was sent.");
    if (!$sendOne($to, '[Test] ' . $subject)) {
        fwrite(STDERR, "The mail server didn't accept the test copy to $to.\n");
        exit(2);
    }
    echo "=== One test copy went to $to. No owner was emailed. ===\n";
    exit(0);
}

// -------------------- The real send --------------------
if (!$todo) {
    echo "=== Everyone on the list has been handled. Nothing to send. ===\n";
    exit(0);
}
if ($dates && !isset($dates[$opt['date']])) {
    stop('Some owners were already told ' . implode(', ', array_keys($dates)) . ', so I stopped. Use the same date. Nothing was sent.');
}
$room  = max(0, $max - $last24);
$batch = array_slice($todo, 0, $room, true);
if (!$batch) stop("$last24 went out in the last 24 hours, which is the limit you set. Run it again tomorrow. Nothing was sent.");
if (!stream_isatty(STDIN)) stop('The real send needs you to type the confirmation yourself. Nothing was sent.');

$note = function (string $key, string $state) use ($fh, $opt): void {
    $line = json_encode(['to' => $key, 'state' => $state, 'at' => time(), 'date' => $opt['date']]) . "\n";
    if (fwrite($fh, $line) !== strlen($line) || !fflush($fh) || !fsync($fh)) {
        stop("I couldn't write the record file, so I stopped here.");
    }
};

$phrase = 'SEND ' . count($batch);
echo "This emails " . count($batch) . (count($batch) === 1 ? ' real person' : ' real people') . " and can't be undone.\n";
echo "Type $phrase to go ahead, or anything else to stop: ";
if (trim((string)fgets(STDIN)) !== $phrase) stop("\nStopped. Nothing was sent.");

// A line cut off by an earlier crash must not swallow the next one.
fwrite($fh, "\n");

$ok = $failed = $slow = $row = $n = 0;
foreach ($batch as $key => $address) {
    if ($n++ > 0) sleep($pause);
    $t0   = microtime(true);
    $good = false;
    if ($reachable()) {
        $note($key, 'sending');
        $t0   = microtime(true);
        $good = $sendOne($address, $subject);
    }
    if ($good) {
        $note($key, 'sent');
        $ok++; $row = 0;
        echo "[$n/" . count($batch) . "] sent\n";
        continue;
    }
    // A long wait can mean the server took the email but its answer got
    // lost. Those are not tried again, so nobody gets the notice twice.
    $late = microtime(true) - $t0 >= 14;
    $note($key, $late ? 'unsure' : 'failed');
    $late ? $slow++ : $failed++;
    echo "[$n/" . count($batch) . "] " . ($late ? 'no answer, not sure if it went' : 'refused') . ": $address\n";
    if (++$row >= 3) {
        echo "Three in a row didn't go, so I stopped.\n";
        break;
    }
}
$left = count($todo) - $ok - $slow;
echo "\n=== Sent $ok. Refused $failed. Not sure $slow. Still to send $left. ===\n";
if ($left > 0) echo "Run the same command again later to send the rest. It skips everyone who was sent.\n";
exit($failed || $slow ? 2 : 0);
