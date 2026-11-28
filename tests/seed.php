<?php
/**
 * Role Synchronizer: test data for a THROW-AWAY OJS 3.3 copy.
 * Never run this on a shared copy or a live site: it creates users and
 * enables the plugin.
 *
 *   php tests/seed.php <ojs root> <base url> [--bulk=N]
 *
 * Uses the first three journals of the copy: A (source), B (target, plugin
 * enabled), C (not involved, plugin disabled). Creates the test users, gives
 * them their roles and writes tests/local.json for http-test.php.
 * --bulk=N adds N more reviewers to journal A (for the large run).
 */

if (PHP_SAPI !== 'cli') exit(1);
if ($argc < 3) {
    fwrite(STDERR, "usage: php seed.php <ojs root> <base url> [--bulk=N]\n");
    exit(1);
}
$root = rtrim($argv[1], '/\\');
$baseUrl = rtrim($argv[2], '/');
$bulk = 0;
foreach (array_slice($argv, 3) as $argument) {
    if (preg_match('/^--bulk=(\d+)$/', $argument, $matches)) $bulk = (int) $matches[1];
}

chdir($root);
require $root . '/tools/bootstrap.inc.php';

use Illuminate\Database\Capsule\Manager as Capsule;

$userDao = DAORegistry::getDAO('UserDAO');
$userGroupDao = DAORegistry::getDAO('UserGroupDAO');

$journals = array();
$contexts = Application::getContextDAO()->getAll();
while (($journal = $contexts->next()) && count($journals) < 3) {
    $journals[] = array('id' => (int) $journal->getId(), 'path' => $journal->getPath());
}
if (count($journals) < 3) {
    fwrite(STDERR, "This copy needs at least three journals.\n");
    exit(1);
}
list($a, $b, $c) = $journals;

$password = bin2hex(random_bytes(9));

function seedUser($username, $password, $hash = null) {
    global $userDao;
    // $hash: one ready hash for the bulk users (hashing 50,000 passwords takes most of an hour)
    if ($user = $userDao->getByUsername($username)) {
        $user->setPassword(Validation::encryptCredentials($username, $password));
        $user->setDisabled(false);
        $user->setMustChangePassword(false);
        $userDao->updateObject($user);
        return (int) $user->getId();
    }
    $user = $userDao->newDataObject();
    $user->setUsername($username);
    $user->setPassword($hash ?: Validation::encryptCredentials($username, $password));
    $user->setEmail($username . '@example.test');
    $user->setGivenName('RS', 'en_US');
    $user->setFamilyName($username, 'en_US');
    $user->setDateRegistered(Core::getCurrentDate());
    $user->setMustChangePassword(false);
    $user->setDisabled(false);
    return (int) $userDao->insertObject($user);
}

function seedGroup($contextId, $roleId) {
    global $userGroupDao;
    $group = $userGroupDao->getByRoleId($contextId, $roleId)->next();
    if (!$group) {
        fwrite(STDERR, "No user group for role $roleId in context $contextId.\n");
        exit(1);
    }
    return (int) $group->getId();
}

function seedAssign($userId, $contextId, $roleId) {
    global $userGroupDao;
    $groupId = seedGroup($contextId, $roleId);
    if (!$userGroupDao->userInGroup($userId, $groupId)) $userGroupDao->assignUserToGroup($userId, $groupId);
}

// username => list of [journal, role]
$users = array(
    // OJS 3.3 opens a journal's plugin settings only for its Journal Managers,
    // so the site administrator is a manager of B as well (as OJS makes the
    // administrator who creates a journal).
    'rs_admin' => array(array(CONTEXT_SITE, ROLE_ID_SITE_ADMIN), array($b['id'], ROLE_ID_MANAGER)),
    // A site administrator with no role in B: the requests still work, the window does not open
    'rs_admin_only' => array(array(CONTEXT_SITE, ROLE_ID_SITE_ADMIN)),
    'rs_reader' => array(array($b['id'], ROLE_ID_READER)),
    'rs_author' => array(array($b['id'], ROLE_ID_AUTHOR)),
    'rs_reviewer' => array(array($b['id'], ROLE_ID_REVIEWER)),
    'rs_subeditor' => array(array($b['id'], ROLE_ID_SUB_EDITOR)),
    'rs_assistant' => array(array($b['id'], ROLE_ID_ASSISTANT)),
    'rs_mgr_a' => array(array($a['id'], ROLE_ID_MANAGER), array($b['id'], ROLE_ID_READER)),
    'rs_mgr_b' => array(array($b['id'], ROLE_ID_MANAGER)),
    'rs_mgr_ab' => array(array($a['id'], ROLE_ID_MANAGER), array($b['id'], ROLE_ID_MANAGER)),
    // People of journal A the runs are going to copy
    'rs_src_reviewer1' => array(array($a['id'], ROLE_ID_REVIEWER)),
    'rs_src_reviewer2' => array(array($a['id'], ROLE_ID_REVIEWER)),
    'rs_src_author' => array(array($a['id'], ROLE_ID_AUTHOR)),
    'rs_src_subeditor' => array(array($a['id'], ROLE_ID_SUB_EDITOR)),
    'rs_src_disabled' => array(array($a['id'], ROLE_ID_REVIEWER)),
    // Has the role in both journals already
    'rs_src_both' => array(array($a['id'], ROLE_ID_REVIEWER), array($b['id'], ROLE_ID_REVIEWER)),
);
foreach ($users as $username => $roles) {
    $userId = seedUser($username, $password);
    foreach ($roles as $role) seedAssign($userId, $role[0], $role[1]);
}
// A user group journal A has and journal B does not (assistant role)
$customGroupId = (int) Capsule::table('user_group_settings as s')
    ->join('user_groups as g', 'g.user_group_id', '=', 's.user_group_id')
    ->where('g.context_id', '=', $a['id'])
    ->where('s.setting_name', '=', 'name')
    ->where('s.setting_value', '=', 'RS Custom Group')
    ->value('g.user_group_id');
if (!$customGroupId) {
    $group = $userGroupDao->newDataObject();
    $group->setRoleId(ROLE_ID_ASSISTANT);
    $group->setContextId($a['id']);
    $group->setDefault(false);
    $group->setName('RS Custom Group', 'en_US');
    $group->setAbbrev('RSC', 'en_US');
    $customGroupId = (int) $userGroupDao->insertObject($group);
}
$customUserId = seedUser('rs_src_custom', $password);
if (!$userGroupDao->userInGroup($customUserId, $customGroupId)) $userGroupDao->assignUserToGroup($customUserId, $customGroupId);

$disabled = $userDao->getByUsername('rs_src_disabled');
$disabled->setDisabled(true);
$userDao->updateObject($disabled);

if ($bulk) {
    $groupId = seedGroup($a['id'], ROLE_ID_REVIEWER);
    $bulkHash = Validation::encryptCredentials('rs_bulk', $password);
    $existing = (int) Capsule::table('users')->where('username', 'like', 'rs\_bulk\_%')->count();
    for ($i = $existing + 1; $i <= $bulk; $i++) {
        $userId = seedUser(sprintf('rs_bulk_%06d', $i), $password, $bulkHash);
        $userGroupDao->assignUserToGroup($userId, $groupId);
        if ($i % 1000 === 0) echo "bulk $i\n";
    }
}

// The plugin: on in B, off everywhere else
$pluginSettingsDao = DAORegistry::getDAO('PluginSettingsDAO');
$pluginSettingsDao->updateSetting($b['id'], 'rolesynchronizerplugin', 'enabled', true, 'bool');
$pluginSettingsDao->updateSetting($a['id'], 'rolesynchronizerplugin', 'enabled', false, 'bool');
$pluginSettingsDao->updateSetting($c['id'], 'rolesynchronizerplugin', 'enabled', false, 'bool');

file_put_contents(__DIR__ . '/local.json', json_encode(array(
    'root' => $root,
    'baseUrl' => $baseUrl,
    'a' => $a, 'b' => $b, 'c' => $c,
    'password' => $password,
    'roles' => array(
        'manager' => ROLE_ID_MANAGER, 'siteAdmin' => ROLE_ID_SITE_ADMIN, 'subEditor' => ROLE_ID_SUB_EDITOR,
        'author' => ROLE_ID_AUTHOR, 'reviewer' => ROLE_ID_REVIEWER, 'assistant' => ROLE_ID_ASSISTANT, 'reader' => ROLE_ID_READER,
    ),
), JSON_PRETTY_PRINT));

echo "A (source) = {$a['path']}, B (target) = {$b['path']}, C = {$c['path']}\n";
echo "users: " . count($users) . ($bulk ? ", bulk reviewers in A: $bulk" : '') . "\n";
echo "wrote tests/local.json\n";
