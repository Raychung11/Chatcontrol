<?php
// Run: php tests/ai_handover_test.php  (no network, no database)
require __DIR__ . '/../inc/ai_handover.php';
function ok($c,$m){ echo ($c?'PASS ':'FAIL ').$m."\n"; if(!$c) $GLOBALS['f']=1; }
$std = [];                                             // workspace on the default words
$hit = fn(string $t, array $c = []) => ai_handover_match($c, $t) !== null;

// The customer wants a person
foreach ([
    'I want to talk to a human', 'Can I speak to your MANAGER?', 'real person please', 'pls let me talk  to someone',
    'I was refunded the wrong amount', 'Two complaints already', 'My order was cancelled!', 'you scammers', 'URGENT!!',
    'Boleh saya cakap dengan orang?', 'nak cakap dgn org la', 'orang betul ada tak', 'Nak buat aduan', 'panggil pengurus',
    'barang rosaknya teruk', 'nak batalkan order', 'Saya marah ni',
    '我要转人工', '請轉人工', '可以找真人吗', '叫你们经理来', '我要投诉', '我要退款', '东西坏了', '你们是骗子',
] as $t) ok($hit($t), 'asks: ' . $t);

// It doesn't: words that only contain one of ours
foreach ([
    'I have an issue with my tissue box', 'Which travel agency is this?', 'Hi, I am Sue', 'How much is the room?',
    'Do you have a management course?', 'Jus oren satu, oranges fresh?', 'Mee segera ada?', 'Agenda hari ini apa?',
    'Ramai orang tak hari ni?', '你是人工智能吗', '有人吗', '价钱多少', '', '[audio]',
] as $t) ok(!$hit($t), 'does not ask: ' . $t);

// A workspace's own list replaces ours, with English or Chinese commas
$own = ['ai_escalation_phrases' => 'Boss，  bill dispute 、老板'];
ok($hit('where is the boss', $own) && $hit('this bill  dispute', $own) && $hit('叫老板', $own), 'own words, any comma');
ok(!$hit('I want a human', $own), 'own list replaces the default');
ok($hit('a/b (test)', ['ai_escalation_phrases' => '(test),a/b']), 'symbols in a word are safe');
ok(count(ai_handover_phrases(['ai_escalation_phrases' => ' , ,'])) === 0, 'only commas = no words');
ok(mb_strlen(AI_DEFAULT_ESCALATION_PHRASES) <= 2000, 'default list fits the settings box');

// The AI's own signal
ok(ai_handover_split_reply('[[HANDOVER]] Baik, team kami akan balas di sini.') === [true, 'Baik, team kami akan balas di sini.'], 'marker taken out');
ok(ai_handover_split_reply("Ok.\n[handover]") === [true, 'Ok.'], 'marker found anywhere, loosely written');
ok(ai_handover_split_reply('[[HANDOVER]]') === [true, ''], 'marker alone');
ok(ai_handover_split_reply(' We are open 9 to 6. ') === [false, 'We are open 9 to 6.'], 'ordinary reply untouched');

// Typed by a person, or sent by a bot
$m = fn(string $id, ?string $src = null) => ['key' => ['id' => $id]] + ($src === null ? [] : ['source' => $src]);
ok(ai_handover_typed_by_person($m('x', 'android')) && ai_handover_typed_by_person($m('x', 'ios')) && ai_handover_typed_by_person($m('x', 'desktop')), 'phone or desktop app');
ok(!ai_handover_typed_by_person($m('3EB0' . str_repeat('A', 18), 'web')), 'WhatsApp Web looks like a bot');
ok(ai_handover_typed_by_person($m('3A' . str_repeat('B', 18))), 'iPhone id, no source');
ok(ai_handover_typed_by_person($m(str_repeat('AC', 16))), 'Android id, no source');
ok(!ai_handover_typed_by_person($m('3EB0' . str_repeat('A', 18))) && !ai_handover_typed_by_person($m('BAE5' . str_repeat('A', 12))), 'bot ids, no source');
ok(!ai_handover_typed_by_person(['key' => []]), 'no id');

// Who has the AI answering by itself
ok(ai_auto_reply_on(['ai_enabled'=>1,'ai_always_on'=>1]) && ai_auto_reply_on(['ai_enabled'=>1,'ai_first_touch'=>1]), 'AI on');
ok(!ai_auto_reply_on(['ai_enabled'=>1]) && !ai_auto_reply_on(['ai_always_on'=>1]), 'AI off or drafts only');
echo empty($GLOBALS["f"]) ? "ALL OK\n" : "FAILURES\n"; exit(empty($GLOBALS["f"]) ? 0 : 1);
