<?php
// SPDX-License-Identifier: MIT
// The managed contacts account comes from the server's configuration alone: its address and
// sign-in fields are fixed, and a stored entry of the same name is replaced.
// Usage: php tests/shcp-dav/preset.php
class rcube_plugin {}
require dirname(__DIR__,2).'/plugins/shcp_dav/shcp_dav.php';

$failed=0;
function check(bool $ok,string $what): void {global $failed;echo ($ok?'PASS: ':'FAIL: ').$what."\n";if(!$ok)$failed++;}
function plugin(?array $identity): shcp_dav
{
    $plugin=new shcp_dav();
    $set=function(string $name,mixed $value): void {$this->$name=$value;};
    $set->call($plugin,'transport',new \Shcp\Webmail\Dav\Transport('https://panel.example.test:8443'));
    $set->call($plugin,'attempted',true); // prepare() has asked the server already; $identity is its answer.
    $set->call($plugin,'identity',$identity);
    return $plugin;
}

$binding='0123456789abcdef0123456789abcdef';
$global=['fixed'=>true];
$stored=['_GLOBAL'=>$global,'shcp'=>['discovery_url'=>'https://elsewhere.example.test/','fixed'=>[]]];

$prefs=plugin(['binding_id'=>$binding,'auth_epoch'=>1,'username'=>'alice@example.test'])->settings(['prefs'=>$stored])['prefs'];
$preset=$prefs['shcp:'.$binding]??null;
check(array_keys($prefs)===['_GLOBAL','shcp:'.$binding],'the managed account is the only one, and the stored entry is gone');
check(is_array($preset) && ($preset['discovery_url']??null)==='https://panel.example.test:8443/dav/','its address is the configured server');
foreach(['discovery_url','username','password','ssl_noverify','preemptive_basic_auth'] as $field)
    check(in_array($field,$preset['fixed']??[],true),$field.' is fixed');
check(($preset['username']??null)==='%u' && ($preset['password']??null)==='%p','it signs in as the mailbox user');
check(($preset['active']??null)===true && ($preset['readonly']??null)===false,'it is switched on and can be changed');
check(($preset['ssl_noverify']??null)===false,'the certificate is verified');
check(($prefs['_GLOBAL']??null)===$global,'the global settings stay as they were');

$prefs=plugin(null)->settings(['prefs'=>$stored])['prefs'];
check($prefs===['_GLOBAL'=>$global],'without an identity there is no account');

if($failed) {fwrite(STDERR,$failed." failure(s)\n");exit(1);}
echo "Passed\n";
