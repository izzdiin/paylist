#!/bin/bash
set -u
cat > /tmp/a49-sess.php <<'PHP'
<?php
ob_start();
$id = 'a49test' . bin2hex(random_bytes(6));
session_id($id);
var_dump(session_start());
$_SESSION['username'] = 'a49-admin-fixture';
session_write_close();
$f = (session_save_path() ?: '/tmp') . '/sess_' . $id;
echo "id=$id file=$f exists=", file_exists($f) ? 'y' : 'n',
     ' size=', file_exists($f) ? filesize($f) : -1,
     ' mode=', file_exists($f) ? decoct(fileperms($f) & 0777) : '-', "\n";
echo "save_path=", session_save_path(), " handler=", ini_get('session.save_handler'), "\n";
PHP
docker cp /tmp/a49-sess.php warganet-staging:/tmp/a49-sess.php
docker exec warganet-staging php /tmp/a49-sess.php
docker exec warganet-staging sh -c 'ls -la /tmp/sess_a49test* 2>/dev/null; id www-data'
