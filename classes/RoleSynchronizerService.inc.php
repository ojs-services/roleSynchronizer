<?php
/**
 * @file plugins/generic/roleSynchronizer/classes/RoleSynchronizerService.inc.php
 *
 * Copyright (c) 2025-2026 OJS Services (ojs-services.com)
 * Distributed under the GNU GPL v3.
 *
 * @class RoleSynchronizerService
 * @brief Plans a copy of role assignments from one journal into another,
 *  runs it in small parts, keeps a record of it and takes it back.
 *
 * It never removes or changes an assignment that was there before; a run
 * only adds, and an undo only removes what that run added.
 *
 * No access control here: the handler decides who may call this.
 */

use Illuminate\Database\Capsule\Manager as Capsule;

class RoleSynchronizerService {

    /** Assignments written (or taken back) per request */
    const CHUNK = 200;

    /** A request stops taking new assignments after this many seconds (slow servers, 30 s limits) */
    const CHUNK_SECONDS = 5;

    /** Users listed per page of the preview */
    const PREVIEW_PAGE = 100;

    /** A run nobody continued for this many seconds no longer blocks the journal */
    const LOCK_SECONDS = 900;

    /** A run that stopped can be continued for this many seconds after it started; later it can only be undone */
    const RESUME_SECONDS = 86400;

    const ITEM_PENDING = 0;
    const ITEM_ADDED = 1;
    const ITEM_SKIPPED = 2; // the user had the assignment when the run reached it
    const ITEM_REMOVED = 3; // taken back by an undo
    const ITEM_KEPT = 4;    // an undo left it in place (the user is in use in this role)
    const ITEM_INVALID = 5; // not added: the user or the user group was no longer there

    const RUN_RUNNING = 'running';
    const RUN_COMPLETED = 'completed';
    const RUN_UNDOING = 'undoing';
    const RUN_UNDONE = 'undone';
    const RUN_PARTLY_UNDONE = 'partlyUndone';

    /** @var RoleSynchronizerPlugin */
    protected $_plugin;

    public function __construct($plugin) {
        $this->_plugin = $plugin;
    }

    //
    // Roles
    //
    /**
     * Roles offered without opening "Advanced"
     * @return array
     */
    public static function getBasicRoleIds() {
        return array((int) ROLE_ID_REVIEWER, (int) ROLE_ID_AUTHOR, (int) ROLE_ID_READER);
    }

    /**
     * Editorial roles: offered under "Advanced" only
     * @return array
     */
    public static function getAdvancedRoleIds() {
        return array((int) ROLE_ID_SUB_EDITOR, (int) ROLE_ID_ASSISTANT, (int) ROLE_ID_SUBSCRIPTION_MANAGER, (int) ROLE_ID_MANAGER);
    }

    /**
     * The roles that can be copied into this journal: known roles the
     * journal has a user group for. The site administrator role is not in
     * either list, so it can never be copied.
     * @param $contextId int
     * @return array role id => ['name' => string, 'advanced' => bool]
     */
    public function getRoles($contextId) {
        $present = array();
        foreach ($this->getGroups($contextId) as $group) $present[$group['roleId']] = true;
        $roles = array();
        foreach (array_merge(self::getBasicRoleIds(), self::getAdvancedRoleIds()) as $roleId) {
            if (!isset($present[$roleId])) continue;
            $roles[$roleId] = array(
                'name' => $this->_plugin->getRoleName($roleId),
                'advanced' => in_array($roleId, self::getAdvancedRoleIds(), true),
            );
        }
        return $roles;
    }

    //
    // User groups
    //
    /**
     * The user groups of a journal with what they are recognised by
     * @param $contextId int
     * @return array
     */
    public function getGroups($contextId) {
        $userGroupDao = DAORegistry::getDAO('UserGroupDAO'); /* @var $userGroupDao UserGroupDAO */
        // Read directly: UserGroupDAO::getSetting() fails for a group that
        // has no such setting (every group an editor created).
        $nameKeys = Capsule::table('user_group_settings as s')
            ->join('user_groups as g', 'g.user_group_id', '=', 's.user_group_id')
            ->where('g.context_id', '=', (int) $contextId)
            ->where('s.setting_name', '=', 'nameLocaleKey')
            ->pluck('s.setting_value', 's.user_group_id')
            ->all();

        $result = $userGroupDao->getByContextId((int) $contextId);
        $groups = array();
        while ($group = $result->next()) {
            $groups[] = array(
                'id' => (int) $group->getId(),
                'roleId' => (int) $group->getRoleId(),
                'label' => (string) $group->getLocalizedName(),
                'nameKey' => isset($nameKeys[$group->getId()]) ? (string) $nameKeys[$group->getId()] : '',
                'names' => $this->_normalize($group->getName(null)),
                'abbrevs' => $this->_normalize($group->getAbbrev(null)),
            );
        }
        return $groups;
    }

    /**
     * @param $values mixed locale => text
     * @return array locale => lower-case trimmed text, empty ones left out
     */
    protected function _normalize($values) {
        $normalized = array();
        foreach ((array) $values as $locale => $value) {
            $value = trim((string) $value);
            if ($value === '') continue;
            $normalized[$locale] = function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
        }
        return $normalized;
    }

    /**
     * The target group that is the same group as the source group: same
     * role, and the same default name key, or else the same name, or else
     * the same abbreviation in a language both groups have.
     * @param $sourceGroup array
     * @param $targetGroups array
     * @return array|null
     */
    public function findSameGroup($sourceGroup, $targetGroups) {
        $sameRole = array();
        foreach ($targetGroups as $targetGroup) {
            if ($targetGroup['roleId'] === $sourceGroup['roleId']) $sameRole[] = $targetGroup;
        }
        if ($sourceGroup['nameKey'] !== '') {
            foreach ($sameRole as $targetGroup) {
                if ($targetGroup['nameKey'] === $sourceGroup['nameKey']) return $targetGroup;
            }
        }
        foreach (array('names', 'abbrevs') as $field) {
            foreach ($sameRole as $targetGroup) {
                if (array_intersect_assoc($sourceGroup[$field], $targetGroup[$field])) return $targetGroup;
            }
        }
        return null;
    }

    //
    // Plan
    //
    /**
     * Clean the options of a request
     * @param $options array
     * @return array|null null when "excludedGroups" is not a list of whole numbers
     */
    public function cleanOptions($options) {
        $excluded = array();
        $list = isset($options['excludedGroups']) ? $options['excludedGroups'] : array();
        if ($list === null || $list === '') $list = array();
        if (!is_array($list)) return null;
        foreach ($list as $groupId) {
            if (!is_scalar($groupId) || !ctype_digit((string) $groupId)) return null;
            $excluded[(int) $groupId] = (int) $groupId;
        }
        sort($excluded);
        return array(
            'firstGroup' => !empty($options['firstGroup']),
            'includeDisabled' => !empty($options['includeDisabled']),
            'excludedGroups' => array_values($excluded),
        );
    }

    /**
     * Work out what a run would add. Nothing is written.
     *
     * @param $sourceId int
     * @param $targetId int
     * @param $roleIds array already limited to the roles of getRoles($targetId)
     * @param $options array from cleanOptions()
     * @param $key string secret the signature is bound to (the server's salt, the user, the session)
     * @return array ['mapping' => array, 'items' => array of [userId, targetGroupId, sourceGroupId], 'signature' => string]
     */
    public function buildPlan($sourceId, $targetId, $roleIds, $options, $key) {
        $sourceId = (int) $sourceId;
        $targetId = (int) $targetId;
        $roleIds = array_values(array_unique(array_map('intval', $roleIds)));
        sort($roleIds);

        $targetGroups = $this->getGroups($targetId);
        $mapping = array();
        $items = array();

        foreach ($this->getGroups($sourceId) as $sourceGroup) {
            if (!in_array($sourceGroup['roleId'], $roleIds, true)) continue;

            $targetGroup = $this->findSameGroup($sourceGroup, $targetGroups);
            $match = 'same';
            if (!$targetGroup) {
                $match = 'none';
                if ($options['firstGroup']) {
                    foreach ($targetGroups as $candidate) {
                        if ($candidate['roleId'] === $sourceGroup['roleId']) {
                            $targetGroup = $candidate;
                            $match = 'first';
                            break;
                        }
                    }
                }
            }
            $excluded = in_array($sourceGroup['id'], $options['excludedGroups'], true);

            $userIds = array();
            if ($targetGroup && !$excluded) {
                $userIds = $this->_usersToAdd($sourceGroup['id'], $targetGroup['id'], $options['includeDisabled'], $match === 'first' ? $targetId : null, $sourceGroup['roleId']);
                foreach ($userIds as $userId) {
                    // Two source groups may lead to one target group: one assignment
                    $items[$userId . ':' . $targetGroup['id']] = array((int) $userId, $targetGroup['id'], $sourceGroup['id']);
                }
            }

            $mapping[] = array(
                'sourceGroupId' => $sourceGroup['id'],
                'sourceName' => $sourceGroup['label'],
                'roleId' => $sourceGroup['roleId'],
                'roleName' => $this->_plugin->getRoleName($sourceGroup['roleId']),
                'targetGroupId' => $targetGroup ? $targetGroup['id'] : null,
                'targetName' => $targetGroup ? $targetGroup['label'] : null,
                'match' => $match,
                'excluded' => $excluded,
                'inSource' => $this->_countUsers($sourceGroup['id'], $options['includeDisabled']),
                'toAdd' => count($userIds),
            );
        }

        ksort($items, SORT_STRING);
        $items = array_values($items);

        return array(
            'mapping' => $mapping,
            'items' => $items,
            // Says "this is still the plan that was previewed", for this user and session only
            'signature' => hash_hmac('sha256', json_encode(array($sourceId, $targetId, $roleIds, $options, $items)), (string) $key),
        );
    }

    /**
     * The users of a source group who do not have the target group yet
     * @param $sourceGroupId int
     * @param $targetGroupId int
     * @param $includeDisabled bool
     * @param $roleContextId int|null set for a "first group" match: leave out users who already have the role in that journal
     * @param $roleId int
     * @return array user ids
     */
    protected function _usersToAdd($sourceGroupId, $targetGroupId, $includeDisabled, $roleContextId, $roleId) {
        $query = Capsule::table('user_user_groups as uug')
            ->join('users as u', 'u.user_id', '=', 'uug.user_id')
            ->where('uug.user_group_id', '=', (int) $sourceGroupId)
            ->whereNotExists(function ($query) use ($targetGroupId) {
                $query->select(Capsule::raw(1))
                    ->from('user_user_groups as t')
                    ->whereColumn('t.user_id', 'uug.user_id')
                    ->where('t.user_group_id', '=', (int) $targetGroupId);
            });
        if (!$includeDisabled) $query->where('u.disabled', '=', 0);
        if ($roleContextId !== null) {
            $query->whereNotExists(function ($query) use ($roleContextId, $roleId) {
                $query->select(Capsule::raw(1))
                    ->from('user_user_groups as r')
                    ->join('user_groups as rg', 'rg.user_group_id', '=', 'r.user_group_id')
                    ->whereColumn('r.user_id', 'uug.user_id')
                    ->where('rg.context_id', '=', (int) $roleContextId)
                    ->where('rg.role_id', '=', (int) $roleId);
            });
        }
        return $query->distinct()->orderBy('uug.user_id')->pluck('uug.user_id')->map(function ($userId) {
            return (int) $userId;
        })->all();
    }

    /**
     * @param $groupId int
     * @param $includeDisabled bool
     * @return int
     */
    protected function _countUsers($groupId, $includeDisabled) {
        $query = Capsule::table('user_user_groups as uug')
            ->join('users as u', 'u.user_id', '=', 'uug.user_id')
            ->where('uug.user_group_id', '=', (int) $groupId);
        if (!$includeDisabled) $query->where('u.disabled', '=', 0);
        return (int) $query->distinct()->count('uug.user_id');
    }

    /**
     * One page of the people a plan adds, for the preview
     * @param $plan array
     * @param $offset int
     * @return array of ['name', 'username', 'group']
     */
    public function describeItems($plan, $offset) {
        $groupNames = array();
        foreach ($plan['mapping'] as $row) {
            if ($row['targetGroupId']) $groupNames[$row['targetGroupId']] = $row['targetName'];
        }
        $userDao = DAORegistry::getDAO('UserDAO'); /* @var $userDao UserDAO */
        $rows = array();
        foreach (array_slice($plan['items'], max(0, (int) $offset), self::PREVIEW_PAGE) as $item) {
            $user = $userDao->getById($item[0]);
            $rows[] = array(
                'name' => $user ? $user->getFullName() : '#' . $item[0],
                'username' => $user ? $user->getUsername() : '',
                'group' => isset($groupNames[$item[1]]) ? $groupNames[$item[1]] : '#' . $item[1],
            );
        }
        return $rows;
    }

    /**
     * @param $plan array
     * @return int number of different users in the plan
     */
    public function countPlanUsers($plan) {
        $users = array();
        foreach ($plan['items'] as $item) $users[$item[0]] = true;
        return count($users);
    }

    //
    // Runs
    //
    /**
     * Is another run (or undo) at work in this journal right now?
     * @param $targetId int
     * @param $exceptRunId int
     * @return bool
     */
    public function isLocked($targetId, $exceptRunId = 0) {
        return Capsule::table('role_synchronizer_runs')
            ->where('target_context_id', '=', (int) $targetId)
            ->whereIn('status', array(self::RUN_RUNNING, self::RUN_UNDOING))
            ->where('date_updated', '>=', $this->_staleDate())
            ->where('run_id', '<>', (int) $exceptRunId)
            ->exists();
    }

    /**
     * @return string runs not touched since this time count as interrupted
     */
    protected function _staleDate() {
        return date('Y-m-d H:i:s', time() - self::LOCK_SECONDS);
    }

    /**
     * Record a run and everything it is going to add. Nothing is assigned
     * yet; step() does that.
     *
     * @param $plan array
     * @param $sourceId int
     * @param $targetId int
     * @param $roleIds array
     * @param $options array
     * @param $userId int who runs it
     * @return int|null run id; null when another run is at work in this journal
     */
    public function start($plan, $sourceId, $targetId, $roleIds, $options, $userId) {
        if ($this->isLocked($targetId)) return null;

        // The run row first and on its own: it is what other requests see as the lock
        $now = Core::getCurrentDate();
        $runId = (int) Capsule::table('role_synchronizer_runs')->insertGetId(array(
            'target_context_id' => (int) $targetId,
            'source_context_id' => (int) $sourceId,
            'user_id' => (int) $userId,
            'status' => self::RUN_RUNNING,
            'role_ids' => json_encode(array_values(array_map('intval', $roleIds))),
            'options' => json_encode($options),
            'total' => count($plan['items']),
            'date_started' => $now,
            'date_updated' => $now,
        ), 'run_id');

        // Two requests at the same moment: the older run keeps the journal
        $first = (int) Capsule::table('role_synchronizer_runs')
            ->where('target_context_id', '=', (int) $targetId)
            ->whereIn('status', array(self::RUN_RUNNING, self::RUN_UNDOING))
            ->where('date_updated', '>=', $this->_staleDate())
            ->min('run_id');
        if ($first !== $runId) {
            Capsule::table('role_synchronizer_runs')->where('run_id', '=', $runId)->delete();
            return null;
        }

        // All planned assignments or none: a run must never have fewer items than its total
        try {
            Capsule::connection()->transaction(function () use ($plan, $runId) {
                foreach (array_chunk($plan['items'], 1000) as $chunk) {
                    $rows = array();
                    foreach ($chunk as $item) {
                        $rows[] = array(
                            'run_id' => $runId,
                            'user_id' => (int) $item[0],
                            'user_group_id' => (int) $item[1],
                            'source_user_group_id' => (int) $item[2],
                            'status' => self::ITEM_PENDING,
                        );
                    }
                    Capsule::table('role_synchronizer_items')->insert($rows);
                }
            });
        } catch (\Throwable $e) {
            Capsule::table('role_synchronizer_items')->where('run_id', '=', $runId)->delete();
            Capsule::table('role_synchronizer_runs')->where('run_id', '=', $runId)->delete();
            throw $e;
        }
        return $runId;
    }

    /**
     * A run of this journal
     * @param $runId int
     * @param $targetId int
     * @return object|null
     */
    public function getRun($runId, $targetId) {
        return Capsule::table('role_synchronizer_runs')
            ->where('run_id', '=', (int) $runId)
            ->where('target_context_id', '=', (int) $targetId)
            ->first();
    }

    /**
     * Can this run still be written on? Only while it is "running" and not
     * older than a day; an older one can only be undone.
     * @param $run object
     * @return bool
     */
    public function canStep($run) {
        return $run->status === self::RUN_RUNNING
            && $run->date_started >= date('Y-m-d H:i:s', time() - self::RESUME_SECONDS);
    }

    /**
     * @param $runId int
     * @return string|null the status of the run as the database has it now
     */
    protected function _currentStatus($runId) {
        return Capsule::table('role_synchronizer_runs')->where('run_id', '=', (int) $runId)->value('status');
    }

    /**
     * Write the next part of a run
     * @param $run object from getRun()
     * @return array ['total', 'added', 'skipped', 'invalid', 'pending', 'finished', 'stopped', 'error']
     */
    public function step($run) {
        $userGroupDao = DAORegistry::getDAO('UserGroupDAO'); /* @var $userGroupDao UserGroupDAO */
        $runId = (int) $run->run_id;
        $targetId = (int) $run->target_context_id;
        $options = (array) json_decode((string) $run->options, true);
        $includeDisabled = !empty($options['includeDisabled']);
        $validGroups = array();
        $error = false;
        $stopped = false;

        $items = Capsule::table('role_synchronizer_items')
            ->where('run_id', '=', $runId)
            ->where('status', '=', self::ITEM_PENDING)
            ->orderBy('item_id')
            ->limit(self::CHUNK)
            ->get();

        // The users of this part: do they still exist, are they disabled?
        $userIds = array();
        foreach ($items as $item) $userIds[] = (int) $item->user_id;
        $disabled = $userIds
            ? Capsule::table('users')->whereIn('user_id', array_values(array_unique($userIds)))->pluck('disabled', 'user_id')->all()
            : array();

        $started = microtime(true);
        $handled = 0;
        foreach ($items as $item) {
            // The rest stays pending for the next request
            if (microtime(true) - $started > self::CHUNK_SECONDS) break;
            // Somebody may have started to undo this run in another window
            if ($handled > 0 && $handled % 25 === 0 && $this->_currentStatus($runId) !== self::RUN_RUNNING) {
                $stopped = true;
                break;
            }
            $handled++;

            $groupId = (int) $item->user_group_id;
            $userId = (int) $item->user_id;
            if (!isset($validGroups[$groupId])) {
                // The group must still be a group of this journal
                $validGroups[$groupId] = (bool) $userGroupDao->contextHasGroup($targetId, $groupId);
            }

            $status = self::ITEM_SKIPPED;
            if (!$validGroups[$groupId] || !isset($disabled[$userId]) || (!$includeDisabled && $disabled[$userId])) {
                // The group was removed, or the user was removed, merged or disabled, after the preview
                $status = self::ITEM_INVALID;
            } elseif (!$userGroupDao->userInGroup($userId, $groupId)) {
                try {
                    // OJS writes this as "insert or leave as it is", so it does not fail when
                    // someone gave the user this group between the check above and here; the
                    // item then counts as added by this run (a window of milliseconds).
                    $userGroupDao->assignUserToGroup($userId, $groupId);
                    $status = self::ITEM_ADDED;
                } catch (\Throwable $e) {
                    // A real failure (the database, for instance): the item stays pending and the request stops
                    error_log('roleSynchronizer: run ' . $runId . ', user ' . $userId . ', group ' . $groupId . ': ' . $e->getMessage());
                    $error = true;
                    break;
                }
            }

            if ($status === self::ITEM_ADDED) {
                // This request wrote the assignment, whatever a parallel request noted
                Capsule::table('role_synchronizer_items')
                    ->where('item_id', '=', (int) $item->item_id)
                    ->whereIn('status', array(self::ITEM_PENDING, self::ITEM_SKIPPED))
                    ->update(array('status' => self::ITEM_ADDED));
            } else {
                Capsule::table('role_synchronizer_items')
                    ->where('item_id', '=', (int) $item->item_id)
                    ->where('status', '=', self::ITEM_PENDING)
                    ->update(array('status' => $status));
            }
        }

        $counts = $this->_countItems($runId);
        $finished = $counts[self::ITEM_PENDING] === 0;
        $now = Core::getCurrentDate();
        $update = array(
            'added' => $counts[self::ITEM_ADDED],
            'skipped' => $counts[self::ITEM_SKIPPED],
            'date_updated' => $now,
        );
        if ($finished) {
            $update['status'] = self::RUN_COMPLETED;
            $update['date_completed'] = $now;
        }
        // Only while the run is still "running": an undo that began meanwhile keeps its state
        Capsule::table('role_synchronizer_runs')
            ->where('run_id', '=', $runId)
            ->where('status', '=', self::RUN_RUNNING)
            ->update($update);
        // Asked again instead of trusting the number of changed rows (0 when nothing differed)
        if (!in_array($this->_currentStatus($runId), array(self::RUN_RUNNING, self::RUN_COMPLETED), true)) $stopped = true;

        return array(
            'total' => (int) $run->total,
            'added' => $counts[self::ITEM_ADDED],
            'skipped' => $counts[self::ITEM_SKIPPED],
            'invalid' => $counts[self::ITEM_INVALID],
            'pending' => $counts[self::ITEM_PENDING],
            'finished' => $finished && !$stopped,
            'stopped' => $stopped,
            'error' => $error,
        );
    }

    /**
     * @param $runId int
     * @return array item status => count, every status present
     */
    protected function _countItems($runId) {
        $counts = array(
            self::ITEM_PENDING => 0, self::ITEM_ADDED => 0, self::ITEM_SKIPPED => 0,
            self::ITEM_REMOVED => 0, self::ITEM_KEPT => 0, self::ITEM_INVALID => 0,
        );
        $rows = Capsule::table('role_synchronizer_items')
            ->select('status', Capsule::raw('COUNT(*) AS item_count'))
            ->where('run_id', '=', (int) $runId)
            ->groupBy('status')
            ->get();
        foreach ($rows as $row) $counts[(int) $row->status] = (int) $row->item_count;
        return $counts;
    }

    //
    // History
    //
    /**
     * What the interface shows as the state of a run
     * @param $run object
     * @return string running | interrupted | completed | undoing | undone | partlyUndone
     */
    public function getDisplayStatus($run) {
        if (in_array($run->status, array(self::RUN_RUNNING, self::RUN_UNDOING), true) && $run->date_updated < $this->_staleDate()) {
            return 'interrupted';
        }
        return $run->status;
    }

    /**
     * The latest runs of a journal, newest first
     * @param $targetId int
     * @param $limit int
     * @return array
     */
    public function getHistory($targetId, $limit = 50) {
        $userDao = DAORegistry::getDAO('UserDAO'); /* @var $userDao UserDAO */
        $contextDao = Application::getContextDAO();
        $runs = Capsule::table('role_synchronizer_runs')
            ->where('target_context_id', '=', (int) $targetId)
            ->orderBy('run_id', 'desc')
            ->limit((int) $limit)
            ->get();

        $history = array();
        foreach ($runs as $run) {
            $user = $userDao->getById((int) $run->user_id);
            $undoUser = $run->undo_user_id ? $userDao->getById((int) $run->undo_user_id) : null;
            $source = $contextDao->getById((int) $run->source_context_id);
            $roleNames = array();
            foreach ((array) json_decode($run->role_ids, true) as $roleId) {
                $roleNames[] = $this->_plugin->getRoleName((int) $roleId);
            }
            $status = $this->getDisplayStatus($run);
            $history[] = array(
                'runId' => (int) $run->run_id,
                'date' => $run->date_started,
                'user' => $user ? $user->getFullName() : '#' . (int) $run->user_id,
                'source' => $source ? $source->getLocalizedName() : '#' . (int) $run->source_context_id,
                'roles' => implode(', ', $roleNames),
                'total' => (int) $run->total,
                'added' => (int) $run->added,
                'skipped' => (int) $run->skipped,
                'removed' => (int) $run->removed,
                'kept' => (int) $run->kept,
                'status' => $status,
                'undoUser' => $undoUser ? $undoUser->getFullName() : null,
                'dateUndone' => $run->date_undone,
                'canContinue' => $status === 'interrupted' && $this->canStep($run),
                'canUndo' => $this->canUndo($run),
            );
        }
        return $history;
    }

    //
    // Undo
    //
    /**
     * @param $run object
     * @return bool
     */
    public function canUndo($run) {
        $status = $this->getDisplayStatus($run);
        if (!in_array($status, array(self::RUN_COMPLETED, self::RUN_PARTLY_UNDONE, 'interrupted'), true)) return false;
        return Capsule::table('role_synchronizer_items')
            ->where('run_id', '=', (int) $run->run_id)
            ->whereIn('status', array(self::ITEM_ADDED, self::ITEM_KEPT))
            ->exists();
    }

    /**
     * Why an undo must leave an assignment in place, if it must
     * @param $userId int
     * @param $groupId int
     * @param $targetId int
     * @param $roleId int role of the group
     * @return string|null 'gone' (nothing to remove), 'stage', 'review' or null (can be removed)
     */
    protected function _undoObstacle($userId, $groupId, $targetId, $roleId) {
        $userGroupDao = DAORegistry::getDAO('UserGroupDAO'); /* @var $userGroupDao UserGroupDAO */
        if (!$userGroupDao->userInGroup($userId, $groupId)) return 'gone';

        $assigned = Capsule::table('stage_assignments')
            ->where('user_id', '=', (int) $userId)
            ->where('user_group_id', '=', (int) $groupId)
            ->exists();
        if ($assigned) return 'stage';

        if ((int) $roleId === (int) ROLE_ID_REVIEWER) {
            $reviewing = Capsule::table('review_assignments as ra')
                ->join('submissions as s', 's.submission_id', '=', 'ra.submission_id')
                ->where('ra.reviewer_id', '=', (int) $userId)
                ->where('s.context_id', '=', (int) $targetId)
                ->exists();
            if ($reviewing) return 'review';
        }
        return null;
    }

    /**
     * What an undo of this run would do. Nothing is written.
     * @param $run object
     * @return array ['removable' => int, 'gone' => int, 'stage' => int, 'review' => int]
     */
    public function previewUndo($run) {
        // Counted in the database (four queries), the same rules as
        // _undoObstacle(): a run can have tens of thousands of items.
        $targetId = (int) $run->target_context_id;
        $items = function () use ($run) {
            return Capsule::table('role_synchronizer_items as i')
                ->where('i.run_id', '=', (int) $run->run_id)
                ->whereIn('i.status', array(self::ITEM_ADDED, self::ITEM_KEPT));
        };
        $present = function ($query) {
            $query->select(Capsule::raw(1))->from('user_user_groups as uug')
                ->whereColumn('uug.user_id', 'i.user_id')
                ->whereColumn('uug.user_group_id', 'i.user_group_id');
        };
        $staged = function ($query) {
            $query->select(Capsule::raw(1))->from('stage_assignments as sa')
                ->whereColumn('sa.user_id', 'i.user_id')
                ->whereColumn('sa.user_group_id', 'i.user_group_id');
        };
        $reviewerGroups = array();
        foreach ($this->_groupRoles($targetId) as $groupId => $roleId) {
            if ((int) $roleId === (int) ROLE_ID_REVIEWER) $reviewerGroups[] = $groupId;
        }

        $total = (int) $items()->count();
        $gone = (int) $items()->whereNotExists($present)->count();
        $stage = (int) $items()->whereExists($present)->whereExists($staged)->count();
        $review = 0;
        if ($reviewerGroups) {
            $review = (int) $items()->whereExists($present)->whereNotExists($staged)
                ->whereIn('i.user_group_id', $reviewerGroups)
                ->whereExists(function ($query) use ($targetId) {
                    $query->select(Capsule::raw(1))->from('review_assignments as ra')
                        ->join('submissions as s', 's.submission_id', '=', 'ra.submission_id')
                        ->whereColumn('ra.reviewer_id', 'i.user_id')
                        ->where('s.context_id', '=', $targetId);
                })->count();
        }
        return array('removable' => $total - $gone - $stage - $review, 'gone' => $gone, 'stage' => $stage, 'review' => $review);
    }

    /**
     * The items an undo still has to look at in this pass: added by the run
     * (or left by an earlier undo), after the place the pass has reached.
     * @param $runId int
     * @param $cursor int
     * @return \Illuminate\Database\Query\Builder
     */
    protected function _undoItems($runId, $cursor) {
        return Capsule::table('role_synchronizer_items')
            ->where('run_id', '=', (int) $runId)
            ->whereIn('status', array(self::ITEM_ADDED, self::ITEM_KEPT))
            ->where('item_id', '>', (int) $cursor);
    }

    /**
     * @param $contextId int
     * @return array user group id => role id
     */
    protected function _groupRoles($contextId) {
        $roles = array();
        foreach ($this->getGroups($contextId) as $group) $roles[$group['id']] = $group['roleId'];
        return $roles;
    }

    /**
     * Mark a run as being undone; the pass starts at the first item
     * @param $run object
     * @param $userId int who undoes it
     * @return bool false when another run is at work in this journal, or this run changed state meanwhile
     */
    public function startUndo($run, $userId) {
        if ($this->isLocked((int) $run->target_context_id, (int) $run->run_id)) return false;
        return (bool) Capsule::table('role_synchronizer_runs')
            ->where('run_id', '=', (int) $run->run_id)
            ->where('status', '=', $run->status)
            ->where('date_updated', '=', $run->date_updated)
            ->update(array(
                'status' => self::RUN_UNDOING,
                'undo_user_id' => (int) $userId,
                'undo_cursor' => 0,
                'date_updated' => Core::getCurrentDate(),
            ));
    }

    /**
     * Take back the next part of a run: only assignments this run added,
     * and only where the user is not in use in that role.
     *
     * Where the pass has reached is kept in the run's row (undo_cursor), and
     * the pass is over when no item is left after that place. Nothing of
     * this comes from the browser.
     *
     * @param $run object from getRun(), status "undoing"
     * @return array ['removed', 'kept', 'finished', 'stopped']
     */
    public function stepUndo($run) {
        $userGroupDao = DAORegistry::getDAO('UserGroupDAO'); /* @var $userGroupDao UserGroupDAO */
        $runId = (int) $run->run_id;
        $targetId = (int) $run->target_context_id;
        $roles = $this->_groupRoles($targetId);
        $cursor = (int) $run->undo_cursor;

        $items = $this->_undoItems($runId, $cursor)->orderBy('item_id')->limit(self::CHUNK)->get();
        $started = microtime(true);
        foreach ($items as $item) {
            // The next request goes on after the cursor
            if (microtime(true) - $started > self::CHUNK_SECONDS) break;
            $groupId = (int) $item->user_group_id;
            $userId = (int) $item->user_id;
            $obstacle = $this->_undoObstacle($userId, $groupId, $targetId, isset($roles[$groupId]) ? $roles[$groupId] : 0);
            if ($obstacle === null) {
                $userGroupDao->removeUserFromGroup($userId, $groupId, $targetId);
            }
            Capsule::table('role_synchronizer_items')
                ->where('item_id', '=', (int) $item->item_id)
                ->update(array('status' => ($obstacle === null || $obstacle === 'gone') ? self::ITEM_REMOVED : self::ITEM_KEPT));
            $cursor = (int) $item->item_id;
        }

        $finished = !$this->_undoItems($runId, $cursor)->exists();
        $counts = $this->_countItems($runId);
        $now = Core::getCurrentDate();
        $update = array(
            'removed' => $counts[self::ITEM_REMOVED],
            'kept' => $counts[self::ITEM_KEPT],
            'undo_cursor' => $cursor,
            'date_updated' => $now,
        );
        if ($finished) {
            $update['status'] = $counts[self::ITEM_KEPT] > 0 ? self::RUN_PARTLY_UNDONE : self::RUN_UNDONE;
            $update['date_undone'] = $now;
        }
        Capsule::table('role_synchronizer_runs')
            ->where('run_id', '=', $runId)
            ->where('status', '=', self::RUN_UNDOING)
            ->update($update);
        $stopped = !in_array($this->_currentStatus($runId), array(self::RUN_UNDOING, self::RUN_UNDONE, self::RUN_PARTLY_UNDONE), true);

        return array(
            'removed' => $counts[self::ITEM_REMOVED],
            'kept' => $counts[self::ITEM_KEPT],
            'finished' => $finished && !$stopped,
            'stopped' => $stopped,
        );
    }
}
