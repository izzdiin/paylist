<?php
// Audit94-B unit PHP asli (iso laptopgrt2): gerbang sink kosong
// + config validate pin provisi. Include authority final;
// cross_receipt_guard.php stub kosong di direktori iso yang sama
// (hanya require, fungsi guard tidak dipanggil unit ini).
require __DIR__ . '/release_authority.php';
$P = 0; $F = 0;
function ck($name, $cond) {
    global $P, $F;
    if ($cond) { $P++; echo "PASS $name\n"; }
    else { $F++; echo "FAIL $name\n"; }
}
$gen = hash('sha256', 'genesis-a94');
$keyFile = $argv[1];
function mkcfg($gen, $keyFile, $prov) {
    $cp = ['url' => 'http://127.0.0.1:18794',
        'allow_http_staging' => true,
        'key_file' => $keyFile, 'timeout_seconds' => 3];
    if ($prov !== null) $cp['provisioning'] = $prov;
    return ['environment' => 'staging',
        'authority_id' => 'a94-staging',
        'trusted_owner_uid' => posix_geteuid(),
        'trusted_group_gid' => posix_getegid(),
        'journal_identity' => ['genesis_sha256' => $gen],
        'checkpoint' => $cp];
}
$provB = ['mode' => 'bootstrap_genesis',
    'provision_id' => 'prov-a94-bootstrap-01',
    'authority_id' => 'a94-staging', 'genesis_sha256' => $gen];
$provE = $provB; $provE['mode'] = 'established';

[$ok] = paylist_checkpoint_config_validate(mkcfg($gen, $keyFile, $provB));
ck('config pin bootstrap sah lolos validate', $ok === true);
[$ok] = paylist_checkpoint_config_validate(mkcfg($gen, $keyFile, $provE));
ck('config pin established sah lolos validate', $ok === true);
[$ok] = paylist_checkpoint_config_validate(mkcfg($gen, $keyFile, null));
ck('config lama tanpa pin BLOCK validate', $ok === false);
$bad = $provB; $bad['authority_id'] = 'lain-auth';
[$ok] = paylist_checkpoint_config_validate(mkcfg($gen, $keyFile, $bad));
ck('pin authority tak persis BLOCK', $ok === false);
$bad = $provB; $bad['genesis_sha256'] = hash('sha256', 'lain');
[$ok] = paylist_checkpoint_config_validate(mkcfg($gen, $keyFile, $bad));
ck('pin genesis tak persis BLOCK', $ok === false);
$bad = $provB; $bad['mode'] = 'rebootstrap';
[$ok] = paylist_checkpoint_config_validate(mkcfg($gen, $keyFile, $bad));
ck('mode provisi asing BLOCK', $ok === false);

ck('gerbang bootstrap tail0 genesis lolos',
    paylist_checkpoint_empty_sink_gate(
        mkcfg($gen, $keyFile, $provB), 0) === null);
ck('gerbang bootstrap kandidat lama tail2 BLOCK',
    paylist_checkpoint_empty_sink_gate(
        mkcfg($gen, $keyFile, $provB), 2) !== null);
ck('gerbang established tail0 BLOCK',
    paylist_checkpoint_empty_sink_gate(
        mkcfg($gen, $keyFile, $provE), 0) !== null);
ck('gerbang established kandidat lama tail2 BLOCK',
    paylist_checkpoint_empty_sink_gate(
        mkcfg($gen, $keyFile, $provE), 2) !== null);
ck('gerbang tanpa pin BLOCK',
    paylist_checkpoint_empty_sink_gate(
        mkcfg($gen, $keyFile, null), 0) !== null);
echo "TOTAL $P/$F\n";
exit($F ? 1 : 0);
