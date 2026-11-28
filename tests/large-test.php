<?php
/**
 * Role Synchronizer: a large run over HTTP, on the throw-away copy prepared
 * with `seed.php <root> <url> --bulk=N`. Run it alone: it is the heavy test.
 *
 *   php tests/large-test.php
 *
 * Copies the reviewers of A into B (preview, run in parts, repeat, undo) and
 * prints the time of each phase. B ends as it started.
 */

if (PHP_SAPI !== 'cli') exit(1);
$local = json_decode((string) @file_get_contents(__DIR__ . '/local.json'), true);
if (!$local) {
    fwrite(STDERR, "tests/local.json is missing: run seed.php first.\n");
    exit(1);
}
$failed = 0;
$jar = tempnam(sys_get_temp_dir(), 'rs');

function request($url, $post = null) {
    global $jar;
    $curl = curl_init($url);
    curl_setopt_array($curl, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 600));
    if ($post !== null) {
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $body = curl_exec($curl);
    curl_close($curl);
    return (string) $body;
}

function check($name, $ok, $detail = '') {
    global $failed;
    if (!$ok) $failed++;
    echo ($ok ? 'ok    ' : 'FAIL  ') . $name . ($detail !== '' ? '  [' . $detail . ']' : '') . "\n";
}

$config = file_get_contents($local['root'] . '/config.inc.php');
preg_match('/^\[database\](.*?)^\[/ms', $config, $section);
$db = array();
foreach (array('host', 'username', 'password', 'name') as $name) {
    $db[$name] = preg_match('/^' . $name . '[ \t]*=[ \t]*"?([^"\r\n]*)"?[ \t]*\r?$/m', $section[1], $matches) ? trim($matches[1]) : '';
}
$pdo = new PDO('mysql:host=' . $db['host'] . ';dbname=' . $db['name'] . ';charset=utf8', $db['username'], $db['password'], array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
function state() {
    global $pdo;
    return implode('|', $pdo->query('SELECT COUNT(*), COALESCE(SUM(user_group_id * 31 + user_id), 0) FROM user_user_groups')->fetch(PDO::FETCH_NUM));
}

$base = $local['baseUrl'] . '/index.php/' . $local['b']['path'];
preg_match('/name="csrfToken" value="([^"]+)"/', request("$base/login"), $matches);
request("$base/login/signIn", array('username' => 'rs_admin', 'password' => $local['password'], 'csrfToken' => $matches[1]));
preg_match('/"csrfToken":\s*"([^"]+)"/', request("$base/user/profile"), $matches);
$csrf = $matches[1];

function call($op, $data = array()) {
    global $base, $csrf;
    $json = json_decode(request("$base/roleSynchronizer/$op", $data + array('csrfToken' => $csrf)), true);
    return is_array($json) && !empty($json['status']) ? $json['content'] : null;
}

$selection = array('sourceJournalId' => $local['a']['id'], 'selectedRoles' => array($local['roles']['reviewer']));
$before = state();

$time = microtime(true);
$preview = call('preview', $selection);
$previewTime = microtime(true) - $time;
check('preview', $preview && $preview['total'] > 0, ($preview ? $preview['total'] : 0) . ' assignments, ' . round($previewTime, 1) . ' s');
check('preview lists one page of people only', $preview && count($preview['items']) <= 100);
$total = $preview['total'];

$time = microtime(true);
$start = call('start', $selection + array('signature' => $preview['signature'], 'confirmed' => 1));
check('start (records every planned assignment)', (bool) $start, round(microtime(true) - $time, 1) . ' s');

$time = microtime(true);
$steps = 0;
$slowest = 0;
$state = null;
do {
    $stepTime = microtime(true);
    $state = call('step', array('runId' => $start['runId']));
    $slowest = max($slowest, microtime(true) - $stepTime);
    $steps++;
} while ($state && !$state['finished'] && $steps < 100000);
$runTime = microtime(true) - $time;
check('run', $state && $state['finished'] && $state['added'] === $total, $steps . ' requests, ' . round($runTime, 1) . ' s, slowest request ' . round($slowest, 1) . ' s');

$again = call('preview', $selection);
check('running it again: nothing to add', $again && $again['total'] === 0);

$time = microtime(true);
$undoPreview = call('undoPreview', array('runId' => $start['runId']));
check('undo preview', $undoPreview && $undoPreview['removable'] === $total, round(microtime(true) - $time, 1) . ' s');

$time = microtime(true);
call('undoStart', array('runId' => $start['runId'], 'confirmed' => 1));
$steps = 0;
do {
    $state = call('undoStep', array('runId' => $start['runId']));
    $steps++;
} while ($state && !$state['finished'] && $steps < 100000);
check('undo', $state && $state['finished'] && $state['removed'] === $total, $steps . ' requests, ' . round(microtime(true) - $time, 1) . ' s');
check('the role assignments are exactly as before', state() === $before);

echo $failed ? "\n$failed FAILED\n" : "\nall passed\n";
exit($failed ? 1 : 0);
