<?php
/**
 * Role Synchronizer: user group matching and option cleaning.
 * Needs no OJS and no database.
 *
 *   php tests/matching-test.php
 */

require dirname(__DIR__) . '/classes/RoleSynchronizerService.inc.php';

$service = new RoleSynchronizerService(null);
$failed = 0;

function check($name, $ok) {
    global $failed;
    if (!$ok) $failed++;
    echo ($ok ? 'ok    ' : 'FAIL  ') . $name . "\n";
}

function group($id, $roleId, $nameKey, $names, $abbrevs = array()) {
    return array('id' => $id, 'roleId' => $roleId, 'label' => reset($names), 'nameKey' => $nameKey, 'names' => $names, 'abbrevs' => $abbrevs);
}

$assistant = 4097;
$reviewer = 4096;
$target = array(
    group(10, $assistant, 'default.groups.name.layoutEditor', array('en_US' => 'layout editor', 'tr_TR' => 'mizanpaj editörü')),
    group(11, $assistant, 'default.groups.name.copyeditor', array('en_US' => 'copyeditor', 'tr_TR' => 'dil editörü')),
    group(12, $assistant, '', array('en_US' => 'statistics editor'), array('en_US' => 'stat')),
    group(13, $reviewer, 'default.groups.name.externalReviewer', array('en_US' => 'reviewer')),
);

$match = $service->findSameGroup(group(1, $assistant, 'default.groups.name.copyeditor', array('en_US' => 'copy editor (renamed)')), $target);
check('default name key wins over a changed name', $match && $match['id'] === 11);

$match = $service->findSameGroup(group(2, $assistant, '', array('en_US' => 'statistics editor')), $target);
check('custom group matches by name', $match && $match['id'] === 12);

$match = $service->findSameGroup(group(3, $assistant, '', array('de_DE' => 'statistics editor')), $target);
check('the same text in another language is not a match', $match === null);

$match = $service->findSameGroup(group(4, $assistant, '', array('en_US' => 'numbers'), array('en_US' => 'stat')), $target);
check('custom group matches by abbreviation', $match && $match['id'] === 12);

$match = $service->findSameGroup(group(5, $reviewer, 'default.groups.name.copyeditor', array('en_US' => 'copyeditor')), $target);
check('a group of another role is never a match', $match === null);

$match = $service->findSameGroup(group(6, $assistant, '', array('en_US' => 'proofreader')), $target);
check('no match: null, not the first group of the role', $match === null);

$match = $service->findSameGroup(group(7, 17, '', array('en_US' => 'section editor')), array());
check('journal without groups: null', $match === null);

$options = $service->cleanOptions(array('firstGroup' => '0', 'includeDisabled' => '', 'excludedGroups' => array('7', '3', '3')));
check('options: switches off unless set', $options['firstGroup'] === false && $options['includeDisabled'] === false);
check('options: excluded groups are sorted integers without repeats', $options['excludedGroups'] === array(3, 7));
check('options: text among the excluded groups is refused', $service->cleanOptions(array('excludedGroups' => array('3', 'x'))) === null);
check('options: a nested list is refused', $service->cleanOptions(array('excludedGroups' => array(array(3)))) === null);
check('options: a single value instead of a list is refused', $service->cleanOptions(array('excludedGroups' => '3')) === null);
check('options: a negative number is refused', $service->cleanOptions(array('excludedGroups' => array('-3'))) === null);

$options = $service->cleanOptions(array('firstGroup' => '1', 'includeDisabled' => 'on'));
check('options: switches on', $options['firstGroup'] === true && $options['includeDisabled'] === true && $options['excludedGroups'] === array());

echo $failed ? "\n$failed FAILED\n" : "\nall passed\n";
exit($failed ? 1 : 0);
