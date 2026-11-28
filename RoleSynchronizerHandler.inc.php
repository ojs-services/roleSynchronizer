<?php
/**
 * @file plugins/generic/roleSynchronizer/RoleSynchronizerHandler.inc.php
 *
 * Copyright (c) 2025-2026 OJS Services (ojs-services.com)
 * Distributed under the GNU GPL v3.
 *
 * @class RoleSynchronizerHandler
 * @brief The requests of the settings window: preview, run, history, undo.
 *
 * Every operation is for a site administrator only, must be a POST with the
 * session's CSRF token, and answers in JSON. The requests carry no user ids
 * and no position: who gets which role, and how far a run or an undo has
 * come, is always worked out on the server.
 */

import('classes.handler.Handler');
import('lib.pkp.classes.core.JSONMessage');

class RoleSynchronizerHandler extends Handler {

    /** @var RoleSynchronizerPlugin */
    protected $_plugin;

    public function __construct() {
        parent::__construct();
        $this->_plugin = PluginRegistry::getPlugin('generic', 'rolesynchronizerplugin');
        $this->addRoleAssignment(
            array(ROLE_ID_SITE_ADMIN),
            array('preview', 'start', 'step', 'history', 'undoPreview', 'undoStart', 'undoStep')
        );
    }

    /**
     * @copydoc PKPHandler::authorize()
     */
    public function authorize($request, &$args, $roleAssignments) {
        import('lib.pkp.classes.security.authorization.ContextAccessPolicy');
        $this->addPolicy(new ContextAccessPolicy($request, $roleAssignments));
        return parent::authorize($request, $args, $roleAssignments);
    }

    //
    // Shared checks
    //
    /**
     * An answer. Every answer to a site administrator carries the session's
     * current CSRF token: OJS renews the token every hour, and a long run
     * must not stop because of that.
     * @param $status bool
     * @param $content mixed
     * @param $attributes array
     * @return JSONMessage
     */
    protected function _answer($status, $content, $attributes = array()) {
        $request = Application::get()->getRequest();
        $attributes['csrfToken'] = (string) $request->getSession()->getCSRFToken();
        return new JSONMessage($status, $content, '0', $attributes);
    }

    /**
     * @param $key string locale key
     * @param $attributes array
     * @return JSONMessage
     */
    protected function _error($key, $attributes = array()) {
        return $this->_answer(false, __('plugins.generic.roleSynchronizer.error.' . $key), $attributes);
    }

    /**
     * The checks every operation starts with. The policy in authorize()
     * already asks for the site administrator role; it is asked again here so
     * that the rule does not depend on one mechanism.
     * @param $request PKPRequest
     * @return JSONMessage|null an error answer, or null when the request may go on
     */
    protected function _guard($request) {
        $context = $request->getContext();
        $user = $request->getUser();
        if (!$this->_plugin || !$context || !$user || !$this->_plugin->isSiteAdmin($user->getId())) {
            // No token in this answer: it is not for a site administrator
            $key = (!$this->_plugin || !$context || !$user) ? 'noContext' : 'notAuthorized';
            return new JSONMessage(false, __('plugins.generic.roleSynchronizer.error.' . $key));
        }
        // No token in the answer to anything but a POST
        if (!$request->isPost()) return new JSONMessage(false, __('plugins.generic.roleSynchronizer.error.csrf'));
        $token = (string) $request->getSession()->getCSRFToken();
        $sent = $request->getUserVar('csrfToken');
        if ($token === '' || !is_string($sent) || !hash_equals($token, $sent)) {
            // "csrfExpired" lets the window try once more with the token of this answer
            return $this->_error('csrf', array('csrfExpired' => true));
        }
        return null;
    }

    /**
     * A whole number from the request, or null when it is anything else
     * (an array, a negative number, text)
     * @param $request PKPRequest
     * @param $name string
     * @return int|null
     */
    protected function _number($request, $name) {
        $value = $request->getUserVar($name);
        if (!is_scalar($value) || !ctype_digit((string) $value)) return null;
        return (int) $value;
    }

    /**
     * Read and check what a preview or a run asks for
     * @param $request PKPRequest
     * @param $service RoleSynchronizerService
     * @return array|JSONMessage [sourceId, roleIds, options] or an error answer
     */
    protected function _readSelection($request, $service) {
        $targetId = (int) $request->getContext()->getId();

        if ($request->getUserVar('sourceJournalId') === null || $request->getUserVar('sourceJournalId') === '') {
            return $this->_error('noSource');
        }
        $sourceId = $this->_number($request, 'sourceJournalId');
        // A journal that is switched off can be a source: the administrator
        // may be moving its people before closing it.
        if (!$sourceId || $sourceId === $targetId || !Application::getContextDAO()->getById($sourceId)) {
            return $this->_error('invalidSource');
        }

        // Only roles this journal has user groups for. A role that is not
        // offered (the site administrator role, an unknown number) stops the
        // request instead of being left out silently.
        $allowedRoles = $service->getRoles($targetId);
        $selected = $request->getUserVar('selectedRoles');
        if ($selected === null || $selected === '') return $this->_error('noRoles');
        if (!is_array($selected)) return $this->_error('invalidRoles');
        $roleIds = array();
        foreach ($selected as $roleId) {
            if (!is_scalar($roleId) || !ctype_digit((string) $roleId) || !isset($allowedRoles[(int) $roleId])) {
                return $this->_error('invalidRoles');
            }
            $roleIds[(int) $roleId] = (int) $roleId;
        }
        if (empty($roleIds)) return $this->_error('noRoles');
        ksort($roleIds);

        $options = $service->cleanOptions(array(
            'firstGroup' => $request->getUserVar('firstGroup'),
            'includeDisabled' => $request->getUserVar('includeDisabled'),
            'excludedGroups' => $request->getUserVar('excludedGroups'),
        ));
        if ($options === null) return $this->_error('invalidRequest');
        return array($sourceId, array_values($roleIds), $options);
    }

    /**
     * Run a part of the work; an unexpected failure goes to the server log,
     * not to the browser. Creating the plugin's tables is part of that work.
     * @param $callback callable
     * @return JSONMessage
     */
    protected function _run($callback) {
        try {
            $this->_plugin->ensureSchema();
            return $callback();
        } catch (\Throwable $e) {
            error_log('roleSynchronizer: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
            return $this->_error('failed');
        }
    }

    //
    // Copy
    //
    /**
     * What a run would add. Writes nothing.
     */
    public function preview($args, $request) {
        if ($error = $this->_guard($request)) return $error;
        return $this->_run(function () use ($request) {
            $service = $this->_plugin->getService();
            $selection = $this->_readSelection($request, $service);
            if ($selection instanceof JSONMessage) return $selection;
            list($sourceId, $roleIds, $options) = $selection;

            $plan = $service->buildPlan($sourceId, (int) $request->getContext()->getId(), $roleIds, $options, $this->_plugin->getPlanKey($request));
            $offset = (int) $this->_number($request, 'offset');
            return $this->_answer(true, array(
                'signature' => $plan['signature'],
                'total' => count($plan['items']),
                'users' => $service->countPlanUsers($plan),
                'mapping' => $offset ? null : $plan['mapping'],
                'offset' => $offset,
                'items' => $service->describeItems($plan, $offset),
            ));
        });
    }

    /**
     * Record a run. The plan is worked out again; the run starts only when
     * it is still the plan the administrator saw and confirmed.
     */
    public function start($args, $request) {
        if ($error = $this->_guard($request)) return $error;
        return $this->_run(function () use ($request) {
            $service = $this->_plugin->getService();
            $selection = $this->_readSelection($request, $service);
            if ($selection instanceof JSONMessage) return $selection;
            list($sourceId, $roleIds, $options) = $selection;
            $targetId = (int) $request->getContext()->getId();

            if (!$request->getUserVar('confirmed')) return $this->_error('notConfirmed');
            if (in_array((int) ROLE_ID_MANAGER, $roleIds, true) && !$request->getUserVar('confirmedManager')) {
                return $this->_error('notConfirmed');
            }

            $plan = $service->buildPlan($sourceId, $targetId, $roleIds, $options, $this->_plugin->getPlanKey($request));
            $signature = $request->getUserVar('signature');
            if (!is_string($signature) || !hash_equals($plan['signature'], $signature)) {
                return $this->_error('planChanged');
            }
            if (empty($plan['items'])) return $this->_error('nothingToAdd');

            $runId = $service->start($plan, $sourceId, $targetId, $roleIds, $options, (int) $request->getUser()->getId());
            if (!$runId) return $this->_error('locked');
            return $this->_answer(true, array('runId' => $runId, 'total' => count($plan['items'])));
        });
    }

    /**
     * @param $request PKPRequest
     * @param $service RoleSynchronizerService
     * @return object|null the run of this journal the request names
     */
    protected function _getRun($request, $service) {
        $runId = $this->_number($request, 'runId');
        return $runId ? $service->getRun($runId, (int) $request->getContext()->getId()) : null;
    }

    /**
     * Write the next part of a run (also continues a run that stopped)
     */
    public function step($args, $request) {
        if ($error = $this->_guard($request)) return $error;
        return $this->_run(function () use ($request) {
            $service = $this->_plugin->getService();
            $run = $this->_getRun($request, $service);
            if (!$run || $run->status !== RoleSynchronizerService::RUN_RUNNING) return $this->_error('invalidRun');
            if (!$service->canStep($run)) return $this->_error('runTooOld');
            if ($service->isLocked((int) $run->target_context_id, (int) $run->run_id)) return $this->_error('locked');

            $state = $service->step($run);
            if ($state['error']) return $this->_error('failed');
            if ($state['stopped']) return $this->_error('invalidRun');
            return $this->_answer(true, $state);
        });
    }

    //
    // History and undo
    //
    /**
     * The runs of this journal
     */
    public function history($args, $request) {
        if ($error = $this->_guard($request)) return $error;
        return $this->_run(function () use ($request) {
            return $this->_answer(true, array(
                'runs' => $this->_plugin->getService()->getHistory((int) $request->getContext()->getId()),
            ));
        });
    }

    /**
     * What an undo of a run would remove and what it would leave. Writes nothing.
     */
    public function undoPreview($args, $request) {
        if ($error = $this->_guard($request)) return $error;
        return $this->_run(function () use ($request) {
            $service = $this->_plugin->getService();
            $run = $this->_getRun($request, $service);
            if (!$run || !$service->canUndo($run)) return $this->_error('invalidRun');
            return $this->_answer(true, $service->previewUndo($run));
        });
    }

    /**
     * Begin the undo of a run
     */
    public function undoStart($args, $request) {
        if ($error = $this->_guard($request)) return $error;
        return $this->_run(function () use ($request) {
            $service = $this->_plugin->getService();
            $run = $this->_getRun($request, $service);
            if (!$run || !$service->canUndo($run)) return $this->_error('invalidRun');
            if (!$request->getUserVar('confirmed')) return $this->_error('notConfirmed');
            if (!$service->startUndo($run, (int) $request->getUser()->getId())) return $this->_error('locked');
            return $this->_answer(true, array('runId' => (int) $run->run_id));
        });
    }

    /**
     * Take back the next part of a run. Where the undo has come is kept on
     * the server; the request names the run and nothing else.
     */
    public function undoStep($args, $request) {
        if ($error = $this->_guard($request)) return $error;
        return $this->_run(function () use ($request) {
            $service = $this->_plugin->getService();
            $run = $this->_getRun($request, $service);
            if (!$run || $run->status !== RoleSynchronizerService::RUN_UNDOING) return $this->_error('invalidRun');
            if ($service->isLocked((int) $run->target_context_id, (int) $run->run_id)) return $this->_error('locked');

            $state = $service->stepUndo($run);
            if ($state['stopped']) return $this->_error('invalidRun');
            return $this->_answer(true, $state);
        });
    }
}
