<?php
// Run: php tests/ai_transport_test.php  (no network, no database)
require __DIR__ . '/../inc/ai_transport.php';
function ok($c,$m){ echo ($c?'PASS ':'FAIL ').$m."\n"; if(!$c) $GLOBALS['f']=1; }
// mapping
ok(ai_provider_model('openai','claude-sonnet-5')==='gpt-6.2-sol','claude sonnet -> sol');
ok(ai_provider_model('openai','claude-haiku-4-5')==='gpt-6-luna','haiku -> luna');
ok(ai_provider_model('openai','claude-opus-5')==='gpt-6.3-astra','opus -> astra');
ok(ai_provider_model('openai','gpt-6.1-terra')==='gpt-6.1-terra','keeps openai id');
ok(ai_provider_model('claude','gpt-6.3-astra')==='claude-opus-5','astra -> opus');
ok(ai_provider_model('claude','gpt-6-luna')==='claude-haiku-4-5','luna -> haiku');
ok(ai_provider_model('claude','')==='claude-haiku-4-5','empty -> haiku');
ok(ai_provider(['ai_provider'=>'openai'])==='openai' && ai_provider([])==='claude','provider');
// request translation
$r = ai_openai_request(['model'=>'gpt-6.2-sol','max_tokens'=>512,
  'system'=>[['type'=>'text','text'=>'SYS A','cache_control'=>['type'=>'ephemeral']],['type'=>'text','text'=>'SYS B']],
  'messages'=>[
    ['role'=>'user','content'=>'hi'],
    ['role'=>'assistant','content'=>'hello'],
    ['role'=>'user','content'=>[['type'=>'text','text'=>'what is this'],['type'=>'image','source'=>['type'=>'base64','media_type'=>'image/png','data'=>'AAA']]]],
    ['role'=>'assistant','content'=>'{'],
  ]]);
$q=$r['request'];
ok($q['input'][0]==['role'=>'developer','content'=>"SYS A\n\nSYS B"],'system joined as developer');
ok(str_contains($q['input'][1]['content'],'{') && $q['input'][1]['role']==='developer','prefill instruction');
ok($q['input'][2]==['role'=>'user','content'=>'hi'] && $q['input'][3]==['role'=>'assistant','content'=>'hello'],'history');
ok($q['input'][4]['content'][1]==['type'=>'input_image','image_url'=>'data:image/png;base64,AAA'],'image');
ok($q['reasoning']['effort']==='low' && $q['max_output_tokens']===4512,'sol effort low + room');
ok($r['prefill']==='{','prefill kept');
// response translation
$resp=['id'=>'r','model'=>'gpt-6.2-sol','status'=>'completed','output'=>[['type'=>'reasoning'],['type'=>'message','content'=>[['type'=>'output_text','text'=>'{"a":1}']]]],'usage'=>['input_tokens'=>10,'output_tokens'=>3]];
$o=ai_openai_response($resp,'{');
ok($o['content'][0]['text']==='"a":1}','prefill stripped like anthropic');
$o=ai_openai_response($resp,'');
ok($o['content'][0]['text']==='{"a":1}' && $o['usage']==['input_tokens'=>10,'output_tokens'=>3] && $o['model']==='gpt-6.2-sol','plain answer');
ok(ai_openai_response(['status'=>'incomplete','output'=>[['type'=>'reasoning']]])===null,'empty -> null');
echo empty($GLOBALS["f"]) ? "ALL OK\n" : "FAILURES\n"; exit(empty($GLOBALS["f"]) ? 0 : 1);
