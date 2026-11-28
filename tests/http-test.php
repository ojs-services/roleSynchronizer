<?php
/**
 * Role Synchronizer: tests over HTTP against a THROW-AWAY OJS 3.3 copy
 * prepared with seed.php. Never run this on a shared copy or a live site.
 *
 *   php tests/http-test.php
 *
 * The rejections (R1-R12) and the accepted paths.
 *
 * Every rejection is checked twice: by the answer, and by the database
 * (user_user_groups and the plugin's tables must be exactly as before).
 */

if (PHP_SAPI !== 'cli') exit(1);

$local = json_decode((string) @file_get_contents(__DIR__ . '/local.json'), true);
if (!$local) {
    fwrite(STDERR, "tests/local.json is missing: run seed.php first.\n");
    exit(1);
}
$roles = $local['roles'];
$failed = 0;

//
// Database (read only)
//
$config = file_get_contents($local['root'] . '/config.inc.php');
preg_match('/^\[database\](.*?)^\[/ms', $config, $section);
$db = array();
foreach (array('host', 'username', 'password', 'name') as $name) {
    // [ \t], not \s: an empty value must not run on into the next line
    $db[$name] = preg_match('/^' . $name . '[ \t]*=[ \t]*"?([^"\r\n]*)"?[ \t]*\r?$/m', $section[1], $matches) ? trim($matches[1]) : '';
}
$pdo = new PDO('mysql:host=' . $db['host'] . ';dbname=' . $db['name'] . ';charset=utf8', $db['username'], $db['password'], array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));

function tableExists($table) {
    global $pdo;
    return (bool) $pdo->query("SHOW TABLES LIKE '$table'")->fetchColumn();
}

/** What the tests must not see change on a rejection */
function snapshot() {
    global $pdo;
    $state = $pdo->query('SELECT COUNT(*), COALESCE(SUM(user_group_id * 31 + user_id), 0) FROM user_user_groups')->fetch(PDO::FETCH_NUM);
    foreach (array('role_synchronizer_runs', 'role_synchronizer_items') as $table) {
        // A missing table counts as empty: the first accepted request after a file-only update creates the tables
        $state[] = tableExists($table) ? $pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn() : 0;
    }
    return implode('|', $state);
}

function hasRole($username, $contextId, $roleId) {
    global $pdo;
    $statement = $pdo->prepare('SELECT COUNT(*) FROM user_user_groups uug JOIN user_groups ug ON ug.user_group_id = uug.user_group_id JOIN users u ON u.user_id = uug.user_id WHERE u.username = ? AND ug.context_id = ? AND ug.role_id = ?');
    $statement->execute(array($username, $contextId, $roleId));
    return (bool) $statement->fetchColumn();
}

function assignmentsIn($contextId) {
    global $pdo;
    $statement = $pdo->prepare('SELECT COUNT(*) FROM user_user_groups uug JOIN user_groups ug ON ug.user_group_id = uug.user_group_id WHERE ug.context_id = ?');
    $statement->execute(array($contextId));
    return (int) $statement->fetchColumn();
}

//
// HTTP
//
class Browser {
    public $jar;
    public $csrf = '';
    public $status = 0;

    public function __construct() {
        $this->jar = tempnam(sys_get_temp_dir(), 'rs');
    }

    public function request($url, $post = null) {
        $curl = curl_init($url);
        curl_setopt_array($curl, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_COOKIEJAR => $this->jar,
            CURLOPT_COOKIEFILE => $this->jar,
            CURLOPT_TIMEOUT => 300,
        ));
        if ($post !== null) {
            curl_setopt($curl, CURLOPT_POST, true);
            curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($post));
        }
        $body = curl_exec($curl);
        $this->status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        return (string) $body;
    }

    /** Read the CSRF token of this session from a page that prints it */
    public function readToken($url) {
        $body = $this->request($url);
        if (preg_match('/name="csrfToken" value="([^"]+)"/', $body, $matches) || preg_match('/"csrfToken":\s*"([^"]+)"/', $body, $matches)) {
            $this->csrf = $matches[1];
        }
        return $this->csrf;
    }
}

function url($journal, $page, $op = '') {
    global $local;
    return $local['baseUrl'] . '/index.php/' . $journal['path'] . '/' . $page . ($op !== '' ? '/' . $op : '');
}

/** A browser logged in as this user (null: not logged in), with the CSRF token of its session */
function browser($username) {
    global $local;
    $browser = new Browser();
    // The login form carries the token of the (still anonymous) session; OJS asks for it on sign-in
    $browser->readToken(url($local['b'], 'login'));
    if ($username !== null) {
        $browser->request(url($local['b'], 'login', 'signIn'), array('username' => $username, 'password' => $local['password'], 'csrfToken' => $browser->csrf));
        $browser->csrf = '';
        $body = $browser->request(url($local['b'], 'user', 'profile'));
        if ($browser->status !== 200) {
            fwrite(STDERR, "Could not log in as $username.\n");
            exit(1);
        }
        if (preg_match('/"csrfToken":\s*"([^"]+)"/', $body, $matches) || preg_match('/name="csrfToken" value="([^"]+)"/', $body, $matches)) $browser->csrf = $matches[1];
    }
    if ($browser->csrf === '') {
        fwrite(STDERR, "No CSRF token for " . ($username === null ? 'the anonymous session' : $username) . ".\n");
        exit(1);
    }
    return $browser;
}

function call($browser, $journal, $op, $data = array(), $token = null) {
    $data['csrfToken'] = $token === null ? $browser->csrf : $token;
    $body = $browser->request(url($journal, 'roleSynchronizer', $op), $data);
    $json = json_decode($body, true);
    return array('status' => $browser->status, 'json' => $json, 'ok' => is_array($json) && !empty($json['status']), 'content' => is_array($json) && isset($json['content']) ? $json['content'] : null);
}

function check($name, $ok, $detail = '') {
    global $failed;
    if (!$ok) $failed++;
    echo ($ok ? 'ok    ' : 'FAIL  ') . $name . ($detail !== '' ? '  [' . $detail . ']' : '') . "\n";
}

/** The request must be refused and the database must not change */
function refused($name, $browser, $journal, $op, $data, $token = null) {
    $before = snapshot();
    $answer = call($browser, $journal, $op, $data, $token);
    check($name, !$answer['ok'] && snapshot() === $before, 'HTTP ' . $answer['status'] . (is_string($answer['content']) ? ', ' . $answer['content'] : ''));
}

$selection = array('sourceJournalId' => $local['a']['id'], 'selectedRoles' => array($roles['reviewer']));

// ---------------------------------------------------------------------------
echo "== Rejections ==\n";
$ops = array('preview', 'start', 'step', 'history', 'undoPreview', 'undoStart', 'undoStep');

$anonymous = browser(null);
foreach ($ops as $op) refused("R1 not logged in: $op", $anonymous, $local['b'], $op, $selection + array('runId' => 1, 'confirmed' => 1));

foreach (array('rs_reader' => 'R2 reader', 'rs_author' => 'R2 author', 'rs_reviewer' => 'R2 reviewer', 'rs_subeditor' => 'R3 section editor', 'rs_assistant' => 'R3 assistant') as $username => $label) {
    $browser = browser($username);
    foreach (array('preview', 'start', 'history') as $op) refused("$label: $op", $browser, $local['b'], $op, $selection + array('confirmed' => 1));
}

$managerA = browser('rs_mgr_a');
refused('R4 manager of A, reader in B: preview', $managerA, $local['b'], 'preview', array('sourceJournalId' => $local['a']['id'], 'selectedRoles' => array($roles['manager'])));
refused('R4 manager of A, reader in B: start', $managerA, $local['b'], 'start', array('sourceJournalId' => $local['a']['id'], 'selectedRoles' => array($roles['manager']), 'confirmed' => 1, 'confirmedManager' => 1));
check('R4 the manager of A is still not a manager of B', !hasRole('rs_mgr_a', $local['b']['id'], $roles['manager']));

foreach (array('rs_mgr_b' => 'R5 manager of B only', 'rs_mgr_ab' => 'R7 manager of both journals') as $username => $label) {
    $browser = browser($username);
    foreach (array('preview', 'start', 'history') as $op) refused("$label: $op", $browser, $local['b'], $op, $selection + array('confirmed' => 1));
}

$admin = browser('rs_admin');
refused('R8 wrong CSRF token', $admin, $local['b'], 'preview', $selection, 'not-the-token');
refused('R8 empty CSRF token', $admin, $local['b'], 'preview', $selection, '');
$before = snapshot();
$body = $admin->request(url($local['b'], 'roleSynchronizer', 'preview') . '?' . http_build_query($selection + array('csrfToken' => $admin->csrf)));
$json = json_decode($body, true);
check('R8 GET instead of POST', empty($json['status']) && snapshot() === $before);

refused('R9 source = target', $admin, $local['b'], 'preview', array('sourceJournalId' => $local['b']['id'], 'selectedRoles' => array($roles['reviewer'])));
refused('R9 source does not exist', $admin, $local['b'], 'preview', array('sourceJournalId' => 999999, 'selectedRoles' => array($roles['reviewer'])));
refused('R9 no source', $admin, $local['b'], 'preview', array('selectedRoles' => array($roles['reviewer'])));
refused('R10 site administrator role', $admin, $local['b'], 'preview', array('sourceJournalId' => $local['a']['id'], 'selectedRoles' => array($roles['siteAdmin'])));
refused('R10 unknown role among valid ones', $admin, $local['b'], 'preview', array('sourceJournalId' => $local['a']['id'], 'selectedRoles' => array($roles['reviewer'], 12345)));
refused('R10 no role', $admin, $local['b'], 'preview', array('sourceJournalId' => $local['a']['id']));

$preview = call($admin, $local['b'], 'preview', $selection);
check('preview for the site administrator', $preview['ok'] && $preview['content']['total'] > 0, $preview['ok'] ? $preview['content']['total'] . ' to add' : 'HTTP ' . $preview['status']);
$signature = $preview['ok'] ? $preview['content']['signature'] : '';
refused('R11 start without confirmation', $admin, $local['b'], 'start', $selection + array('signature' => $signature));
refused('R11 start with a wrong plan signature', $admin, $local['b'], 'start', $selection + array('signature' => str_repeat('0', 64), 'confirmed' => 1));
refused('R11 start with another selection than the previewed one', $admin, $local['b'], 'start', array('sourceJournalId' => $local['a']['id'], 'selectedRoles' => array($roles['reviewer'], $roles['author']), 'signature' => $signature, 'confirmed' => 1));
refused('R11 manager role without the second confirmation', $admin, $local['b'], 'start', array('sourceJournalId' => $local['a']['id'], 'selectedRoles' => array($roles['manager']), 'signature' => $signature, 'confirmed' => 1));
refused('R11 user ids in the request change nothing', $admin, $local['b'], 'start', $selection + array('signature' => $signature, 'userIds' => array(1, 2, 3)));
refused('step of a run that does not exist', $admin, $local['b'], 'step', array('runId' => 999999));

$before = snapshot();
$answer = call($admin, $local['c'], 'preview', $selection);
check('R12 journal where the plugin is off', !$answer['ok'] && snapshot() === $before, 'HTTP ' . $answer['status']);

// ---------------------------------------------------------------------------
echo "\n== Accepted paths (site administrator) ==\n";
$others = assignmentsIn($local['a']['id']) . '/' . assignmentsIn($local['c']['id']);
$beforeB = assignmentsIn($local['b']['id']);

$mapped = false;
foreach ($preview['content']['mapping'] as $group) {
    if ($group['roleId'] == $roles['reviewer'] && $group['match'] === 'same') $mapped = true;
}
check('the reviewer group of A is matched to the reviewer group of B', $mapped);
check('preview did not write anything', assignmentsIn($local['b']['id']) === $beforeB);

$start = call($admin, $local['b'], 'start', $selection + array('signature' => $signature, 'confirmed' => 1));
check('start', $start['ok'], $start['ok'] ? 'run ' . $start['content']['runId'] : (string) $start['content']);
$runId = $start['ok'] ? $start['content']['runId'] : 0;

$second = call($admin, $local['b'], 'start', $selection + array('signature' => $signature, 'confirmed' => 1));
check('a second start while the run is at work is refused', !$second['ok']);

$state = null;
for ($i = 0; $i < 1000; $i++) {
    $step = call($admin, $local['b'], 'step', array('runId' => $runId));
    if (!$step['ok']) break;
    $state = $step['content'];
    if ($state['finished']) break;
}
check('the run finishes', $state && $state['finished'], $state ? $state['added'] . ' added, ' . $state['skipped'] . ' skipped' : '');
check('preview count = rows written', $state && $state['added'] === $preview['content']['total'] && assignmentsIn($local['b']['id']) === $beforeB + $preview['content']['total']);
check('a reviewer of A is now a reviewer of B', hasRole('rs_src_reviewer1', $local['b']['id'], $roles['reviewer']));
check('the disabled account was left out', !hasRole('rs_src_disabled', $local['b']['id'], $roles['reviewer']));
check('roles that were not selected were not copied', !hasRole('rs_src_author', $local['b']['id'], $roles['author']) && !hasRole('rs_src_subeditor', $local['b']['id'], $roles['subEditor']));
check('other journals untouched', $others === assignmentsIn($local['a']['id']) . '/' . assignmentsIn($local['c']['id']));
refused('step of a finished run', $admin, $local['b'], 'step', array('runId' => $runId));

$again = call($admin, $local['b'], 'preview', $selection);
check('running it again: nothing to add', $again['ok'] && $again['content']['total'] === 0);
refused('start with nothing to add', $admin, $local['b'], 'start', $selection + array('signature' => $again['ok'] ? $again['content']['signature'] : '', 'confirmed' => 1));

$history = call($admin, $local['b'], 'history');
$latest = $history['ok'] && $history['content']['runs'] ? $history['content']['runs'][0] : null;
check('the run is in the history', $latest && $latest['runId'] === $runId && $latest['status'] === 'completed' && $latest['added'] === $preview['content']['total']);

$other = browser('rs_mgr_ab');
refused('undo by a Journal Manager', $other, $local['b'], 'undoStart', array('runId' => $runId, 'confirmed' => 1));
refused('undo without confirmation', $admin, $local['b'], 'undoStart', array('runId' => $runId));
refused('undo of a run from another journal address', $admin, $local['a'], 'undoStart', array('runId' => $runId, 'confirmed' => 1));

$undoPreview = call($admin, $local['b'], 'undoPreview', array('runId' => $runId));
check('undo preview', $undoPreview['ok'] && $undoPreview['content']['removable'] === $preview['content']['total'], $undoPreview['ok'] ? json_encode($undoPreview['content']) : '');
$undo = call($admin, $local['b'], 'undoStart', array('runId' => $runId, 'confirmed' => 1));
// A made-up position in the request must not end the undo with the roles still in place
$fake = call($admin, $local['b'], 'undoStep', array('runId' => $runId, 'afterItemId' => 999999999, 'lastItemId' => 999999999, 'undo_cursor' => 999999999));
$removedNow = $beforeB + $preview['content']['total'] - assignmentsIn($local['b']['id']);
check('undo with a made-up position: "finished" only when the roles are really gone', $fake['ok'] && $fake['content']['removed'] === $removedNow && $removedNow > 0
    && (!$fake['content']['finished'] || assignmentsIn($local['b']['id']) === $beforeB), $fake['ok'] ? $fake['content']['removed'] . ' removed, finished=' . json_encode($fake['content']['finished']) : (string) $fake['content']);
$state = $fake['ok'] ? $fake['content'] : null;
for ($i = 0; $state && !$state['finished'] && $i < 1000; $i++) {
    $step = call($admin, $local['b'], 'undoStep', array('runId' => $runId));
    if (!$step['ok']) break;
    $state = $step['content'];
}
check('the undo finishes', $state && $state['finished'], $state ? $state['removed'] . ' removed, ' . $state['kept'] . ' kept' : '');
check('after the undo B has exactly the assignments it had before', assignmentsIn($local['b']['id']) === $beforeB);
check('an assignment that was there before the run is still there', hasRole('rs_src_both', $local['b']['id'], $roles['reviewer']) && hasRole('rs_reviewer', $local['b']['id'], $roles['reviewer']));
refused('a second undo of the same run', $admin, $local['b'], 'undoStart', array('runId' => $runId, 'confirmed' => 1));

// ---------------------------------------------------------------------------
echo "\n== Options ==\n";

function runToEnd($browser, $journal, $runId) {
    $state = null;
    for ($i = 0; $i < 1000; $i++) {
        $step = call($browser, $journal, 'step', array('runId' => $runId));
        if (!$step['ok']) return null;
        $state = $step['content'];
        if ($state['finished']) break;
    }
    return $state;
}

function undoToEnd($browser, $journal, $runId) {
    $undo = call($browser, $journal, 'undoStart', array('runId' => $runId, 'confirmed' => 1));
    $state = null;
    for ($i = 0; $undo['ok'] && $i < 1000; $i++) {
        $step = call($browser, $journal, 'undoStep', array('runId' => $runId));
        if (!$step['ok']) return null;
        $state = $step['content'];
        if ($state['finished']) break;
    }
    return $state;
}

$base = $preview['content']['total'];
$withDisabled = call($admin, $local['b'], 'preview', $selection + array('includeDisabled' => 1));
// The copy may have disabled reviewers of its own besides rs_src_disabled
$statement = $pdo->prepare('SELECT COUNT(DISTINCT u.user_id) FROM users u JOIN user_user_groups uug ON uug.user_id = u.user_id JOIN user_groups g ON g.user_group_id = uug.user_group_id
    WHERE g.context_id = ? AND g.role_id = ? AND u.disabled = 1
    AND NOT EXISTS (SELECT 1 FROM user_user_groups t JOIN user_groups tg ON tg.user_group_id = t.user_group_id WHERE t.user_id = u.user_id AND tg.context_id = ? AND tg.role_id = ?)');
$statement->execute(array($local['a']['id'], $roles['reviewer'], $local['b']['id'], $roles['reviewer']));
$disabledReviewers = (int) $statement->fetchColumn();
check('"also copy disabled accounts" adds the disabled reviewers', $withDisabled['ok'] && $disabledReviewers > 0 && $withDisabled['content']['total'] === $base + $disabledReviewers, $base . ' + ' . $disabledReviewers);

$reviewerGroup = 0;
foreach ($preview['content']['mapping'] as $group) {
    if ($group['roleId'] == $roles['reviewer']) $reviewerGroup = $group['sourceGroupId'];
}
$without = call($admin, $local['b'], 'preview', $selection + array('excludedGroups' => array($reviewerGroup)));
check('a group left out in the preview adds nothing', $without['ok'] && $without['content']['total'] === 0 && $without['content']['signature'] !== $signature);

$assistants = array('sourceJournalId' => $local['a']['id'], 'selectedRoles' => array($roles['assistant']));
$skipped = call($admin, $local['b'], 'preview', $assistants);
$custom = null;
foreach ($skipped['ok'] ? $skipped['content']['mapping'] : array() as $group) {
    if ($group['sourceName'] === 'RS Custom Group') $custom = $group;
}
check('a group B does not have is skipped by default', $custom && $custom['match'] === 'none' && $custom['toAdd'] === 0 && $custom['targetGroupId'] === null);
$first = call($admin, $local['b'], 'preview', $assistants + array('firstGroup' => 1));
$custom = null;
foreach ($first['ok'] ? $first['content']['mapping'] : array() as $group) {
    if ($group['sourceName'] === 'RS Custom Group') $custom = $group;
}
check('"first group of the role" maps it and adds its user', $custom && $custom['match'] === 'first' && $custom['toAdd'] === 1);

// The Journal Manager role: only with the second confirmation
$managers = array('sourceJournalId' => $local['a']['id'], 'selectedRoles' => array($roles['manager']));
$managerPreview = call($admin, $local['b'], 'preview', $managers);
$managerStart = call($admin, $local['b'], 'start', $managers + array('signature' => $managerPreview['content']['signature'], 'confirmed' => 1, 'confirmedManager' => 1));
$state = $managerStart['ok'] ? runToEnd($admin, $local['b'], $managerStart['content']['runId']) : null;
check('Journal Manager role with both confirmations', $state && $state['finished'] && hasRole('rs_mgr_a', $local['b']['id'], $roles['manager']));
$state = $managerStart['ok'] ? undoToEnd($admin, $local['b'], $managerStart['content']['runId']) : null;
check('and its undo', $state && $state['finished'] && !hasRole('rs_mgr_a', $local['b']['id'], $roles['manager']) && hasRole('rs_mgr_ab', $local['b']['id'], $roles['manager']));

// ---------------------------------------------------------------------------
echo "\n== A run that stopped, and an undo that must leave a user ==\n";
$fresh = call($admin, $local['b'], 'preview', $selection);
$start = call($admin, $local['b'], 'start', $selection + array('signature' => $fresh['content']['signature'], 'confirmed' => 1));
$runId = $start['ok'] ? $start['content']['runId'] : 0;
check('a run recorded but not written yet adds nothing', $start['ok'] && assignmentsIn($local['b']['id']) === $beforeB);
refused('undo while the run is at work', $admin, $local['b'], 'undoStart', array('runId' => $runId, 'confirmed' => 1));

// The test plays "the browser was closed 20 minutes ago"
$pdo->prepare('UPDATE role_synchronizer_runs SET date_updated = ? WHERE run_id = ?')->execute(array(date('Y-m-d H:i:s', time() - 1200), $runId));
$history = call($admin, $local['b'], 'history');
$latest = $history['ok'] ? $history['content']['runs'][0] : null;
check('it shows as stopped and can be continued', $latest && $latest['runId'] === $runId && $latest['status'] === 'interrupted' && $latest['canContinue']);
$state = runToEnd($admin, $local['b'], $runId);
check('continuing finishes it', $state && $state['finished'] && $state['added'] === $base);

// One of the new reviewers gets assigned to a submission of B in that role
$submissionId = (int) $pdo->query('SELECT submission_id FROM submissions WHERE context_id = ' . (int) $local['b']['id'] . ' LIMIT 1')->fetchColumn();
$item = $pdo->query('SELECT i.user_id, i.user_group_id FROM role_synchronizer_items i JOIN users u ON u.user_id = i.user_id WHERE i.run_id = ' . (int) $runId . " AND u.username = 'rs_src_reviewer1'")->fetch(PDO::FETCH_ASSOC);
if ($submissionId && $item) {
    $pdo->prepare('INSERT INTO stage_assignments (submission_id, user_group_id, user_id, date_assigned, recommend_only, can_change_metadata) VALUES (?, ?, ?, NOW(), 0, 0)')->execute(array($submissionId, $item['user_group_id'], $item['user_id']));
    $undoPreview = call($admin, $local['b'], 'undoPreview', array('runId' => $runId));
    check('undo preview: one stays', $undoPreview['ok'] && $undoPreview['content']['stage'] === 1 && $undoPreview['content']['removable'] === $base - 1, json_encode($undoPreview['content']));
    $state = undoToEnd($admin, $local['b'], $runId);
    check('undo: the assigned user keeps the role, the others lose it', $state && $state['kept'] === 1 && $state['removed'] === $base - 1
        && hasRole('rs_src_reviewer1', $local['b']['id'], $roles['reviewer']) && !hasRole('rs_src_reviewer2', $local['b']['id'], $roles['reviewer']));
    $history = call($admin, $local['b'], 'history');
    check('the run shows as partly undone and can be undone again', $history['content']['runs'][0]['status'] === 'partlyUndone' && $history['content']['runs'][0]['canUndo']);

    $pdo->prepare('DELETE FROM stage_assignments WHERE submission_id = ? AND user_group_id = ? AND user_id = ?')->execute(array($submissionId, $item['user_group_id'], $item['user_id']));
    $state = undoToEnd($admin, $local['b'], $runId);
    check('once the user is free the rest is undone', $state && $state['finished'] && $state['kept'] === 0 && assignmentsIn($local['b']['id']) === $beforeB);
} else {
    echo "SKIPPED  undo that leaves a user (journal B has no submission)\n";
    undoToEnd($admin, $local['b'], $runId);
}
check('at the end B has exactly the assignments it had before', assignmentsIn($local['b']['id']) === $beforeB);

// ---------------------------------------------------------------------------
echo "\n== Request shape, token, signature ==\n";
refused('source journal sent as a list', $admin, $local['b'], 'preview', array('sourceJournalId' => array($local['a']['id']), 'selectedRoles' => array($roles['reviewer'])));
refused('roles sent as one value', $admin, $local['b'], 'preview', array('sourceJournalId' => $local['a']['id'], 'selectedRoles' => $roles['reviewer']));
refused('left-out groups sent as nested lists', $admin, $local['b'], 'preview', $selection + array('excludedGroups' => array(array(1))));
refused('left-out groups with text', $admin, $local['b'], 'preview', $selection + array('excludedGroups' => array('1 OR 1=1')));
refused('run id sent as a list', $admin, $local['b'], 'step', array('runId' => array(1)));
refused('run id negative', $admin, $local['b'], 'undoPreview', array('runId' => '-1'));
$fresh = call($admin, $local['b'], 'preview', $selection);
refused('signature sent as a list', $admin, $local['b'], 'start', $selection + array('signature' => array($fresh['content']['signature']), 'confirmed' => 1));

check('answers to the administrator carry the current form token', isset($fresh['json']['csrfToken']) && $fresh['json']['csrfToken'] === $admin->csrf);
$wrong = call($admin, $local['b'], 'history', array(), 'not-the-token');
check('a wrong token: refused, marked as expired, the answer brings the valid token', !$wrong['ok'] && !empty($wrong['json']['csrfExpired']) && $wrong['json']['csrfToken'] === $admin->csrf);
$body = $anonymous->request(url($local['b'], 'roleSynchronizer', 'history'), array('csrfToken' => $anonymous->csrf));
check('no token in the answer to a visitor', strpos($body, 'csrfToken') === false);
$body = $admin->request(url($local['b'], 'roleSynchronizer', 'history') . '?csrfToken=' . $admin->csrf);
check('no token in the answer to a GET', strpos($body, '"csrfToken"') === false);

// The signature of a preview belongs to the session it was made in
$adminAgain = browser('rs_admin');
refused('a signature from another session of the same administrator', $adminAgain, $local['b'], 'start', $selection + array('signature' => $fresh['content']['signature'], 'confirmed' => 1));
$own = call($adminAgain, $local['b'], 'preview', $selection);
check('that session gets its own signature for the same plan', $own['ok'] && $own['content']['total'] === $fresh['content']['total'] && $own['content']['signature'] !== $fresh['content']['signature']);

// ---------------------------------------------------------------------------
echo "\n== A user who is disabled after the preview; a run that is too old ==\n";
$start = call($admin, $local['b'], 'start', $selection + array('signature' => $fresh['content']['signature'], 'confirmed' => 1));
$runId = $start['ok'] ? $start['content']['runId'] : 0;
$pdo->exec("UPDATE users SET disabled = 1 WHERE username = 'rs_src_reviewer2'");
$state = runToEnd($admin, $local['b'], $runId);
$pdo->exec("UPDATE users SET disabled = 0 WHERE username = 'rs_src_reviewer2'");
check('the user disabled meanwhile is not added and is counted apart', $state && $state['finished'] && $state['invalid'] === 1 && $state['added'] === $base - 1
    && !hasRole('rs_src_reviewer2', $local['b']['id'], $roles['reviewer']) && hasRole('rs_src_reviewer1', $local['b']['id'], $roles['reviewer']), $state ? json_encode($state) : '');
$state = undoToEnd($admin, $local['b'], $runId);
check('its undo', $state && $state['finished'] && assignmentsIn($local['b']['id']) === $beforeB);

$fresh = call($admin, $local['b'], 'preview', $selection);
$start = call($admin, $local['b'], 'start', $selection + array('signature' => $fresh['content']['signature'], 'confirmed' => 1));
$runId = $start['ok'] ? $start['content']['runId'] : 0;
// The test plays "this run was started two days ago and never continued"
$pdo->prepare('UPDATE role_synchronizer_runs SET date_started = ?, date_updated = ? WHERE run_id = ?')->execute(array(date('Y-m-d H:i:s', time() - 2 * 86400), date('Y-m-d H:i:s', time() - 2 * 86400), $runId));
$history = call($admin, $local['b'], 'history');
$latest = $history['ok'] ? $history['content']['runs'][0] : null;
check('a run older than a day is not offered for continuing', $latest && $latest['runId'] === $runId && $latest['status'] === 'interrupted' && !$latest['canContinue']);
refused('and its step is refused', $admin, $local['b'], 'step', array('runId' => $runId));
$again = call($admin, $local['b'], 'preview', $selection);
check('it does not block a new copy', $again['ok'] && $again['content']['total'] === $base);
check('at the end B has exactly the assignments it had before', assignmentsIn($local['b']['id']) === $beforeB);

echo $failed ? "\n$failed FAILED\n" : "\nall passed\n";
exit($failed ? 1 : 0);
