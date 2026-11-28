<?php
/**
 * @file plugins/generic/roleSynchronizer/RoleSynchronizerPlugin.inc.php
 *
 * Copyright (c) 2025-2026 OJS Services (ojs-services.com)
 * Distributed under the GNU GPL v3.
 *
 * @class RoleSynchronizerPlugin
 * @brief Copies user role assignments from another journal of the same
 *  installation into the current journal (OJS 3.3). Only a site
 *  administrator can use it.
 */

import('lib.pkp.classes.plugins.GenericPlugin');

class RoleSynchronizerPlugin extends GenericPlugin {

    /** This product's locale keys start with this */
    const LOCALE_PREFIX = 'plugins.generic.roleSynchronizer.';

    /** Changes when the plugin's tables change */
    const SCHEMA_VERSION = '1.1.0.0';

    /** Registered the English fallback in this request already */
    private static $_englishFallbackRegistered = false;

    /**
     * @copydoc Plugin::register()
     */
    public function register($category, $path, $mainContextId = null) {
        $success = parent::register($category, $path, $mainContextId);
        // Before the "enabled" check: the plugin list shows the name and the
        // description of a plugin that is switched off as well.
        $this->_registerEnglishFallback();
        if ($success && $this->getEnabled($mainContextId)) {
            HookRegistry::register('LoadHandler', array($this, 'setupHandler'));
        }
        return $success;
    }

    /**
     * English fallback for this product's own texts (OJS 3.3 shows ##key##
     * for a missing key). Only keys with this product's prefix; the English
     * file is read directly, not registered for the language, so OJS's own
     * translations are never replaced.
     */
    private function _registerEnglishFallback() {
        if (self::$_englishFallbackRegistered) return;
        self::$_englishFallbackRegistered = true;
        $this->_refreshLocaleCache();
        $englishPath = $this->getPluginPath() . '/locale/en_US/locale.po';
        HookRegistry::register('PKPLocale::translate', function ($hookName, $args) use ($englishPath) {
            $key = (string) $args[0];
            $locale = (string) $args[2];
            $value =& $args[4];
            if ($locale === 'en_US' || strpos($key, self::LOCALE_PREFIX) !== 0) return false;
            static $english = null;
            if ($english === null) {
                import('lib.pkp.classes.i18n.LocaleFile');
                $english = new LocaleFile('en_US', $englishPath);
            }
            $text = $english->isValid() ? $english->translate($key, (array) $args[1]) : null;
            if ($text === null) return false; // not in English either: stays ##key##
            $value = $text;
            return true;
        });
    }

    /**
     * OJS 3.3 rebuilds the compiled copy of a locale file only when the .po
     * file is newer than the copy. A package keeps the time it was built, so
     * after an update the new texts may not show. When the size or the time
     * of this plugin's locale files changes, remove this plugin's own
     * compiled copies; OJS builds them again on the next use.
     */
    private function _refreshLocaleCache() {
        $dir = $this->getPluginPath() . '/locale';
        $files = array();
        foreach ((array) @scandir($dir) as $locale) {
            // The same path string OJS uses (Plugin::getLocaleFilename()), so the same cache name.
            if ($locale !== '.' && $locale !== '..' && is_file("$dir/$locale/locale.po")) $files[] = "$dir/$locale/locale.po";
        }
        $signature = '';
        foreach ($files as $file) $signature .= $file . ':' . filesize($file) . ':' . filemtime($file) . ';';
        $signature = md5($signature);
        import('lib.pkp.classes.cache.CacheManager');
        $cacheDir = CacheManager::getFileCachePath();
        $marker = $cacheDir . DIRECTORY_SEPARATOR . 'roleSynchronizer' . DIRECTORY_SEPARATOR . 'locale-files.txt';
        if (@file_get_contents($marker) === $signature) return;
        foreach ($files as $file) @unlink($cacheDir . DIRECTORY_SEPARATOR . 'fc-locale-' . md5($file) . '.php');
        if (!is_dir(dirname($marker))) @mkdir(dirname($marker), 0775, true);
        @file_put_contents($marker, $signature);
    }

    /**
     * Route <journal>/roleSynchronizer/... to the plugin's handler
     */
    public function setupHandler($hookName, $params) {
        if ($params[0] === 'roleSynchronizer') {
            define('HANDLER_CLASS', 'RoleSynchronizerHandler');
            $this->import('RoleSynchronizerHandler');
            return true;
        }
        return false;
    }

    /**
     * @copydoc Plugin::getDisplayName()
     */
    public function getDisplayName() {
        return __('plugins.generic.roleSynchronizer.displayName');
    }

    /**
     * @copydoc Plugin::getDescription()
     */
    public function getDescription() {
        return __('plugins.generic.roleSynchronizer.description');
    }

    /**
     * @copydoc Plugin::getActions()
     */
    public function getActions($request, $actionArgs) {
        $actions = parent::getActions($request, $actionArgs);
        $user = $request->getUser();
        if (!$this->getEnabled() || !$request->getContext() || !$user || !$this->isSiteAdmin($user->getId())) {
            return $actions;
        }

        $router = $request->getRouter();
        import('lib.pkp.classes.linkAction.request.AjaxModal');
        array_unshift($actions, new LinkAction(
            'settings',
            new AjaxModal(
                $router->url($request, null, null, 'manage', null, array(
                    'verb' => 'settings',
                    'plugin' => $this->getName(),
                    'category' => 'generic'
                )),
                $this->getDisplayName()
            ),
            __('manager.plugins.settings'),
            null
        ));

        return $actions;
    }

    /**
     * @copydoc Plugin::manage()
     */
    public function manage($args, $request) {
        switch ($request->getUserVar('verb')) {
            case 'settings':
                return $this->showSettings($request);
            default:
                return parent::manage($args, $request);
        }
    }

    /**
     * @copydoc Plugin::getInstallMigration()
     */
    public function getInstallMigration() {
        $this->import('classes.migration.RoleSynchronizerSchemaMigration');
        return new RoleSynchronizerSchemaMigration();
    }

    /**
     * Create the plugin's tables if they are missing (the plugin folder was
     * copied in place instead of being installed or upgraded through OJS).
     */
    public function ensureSchema() {
        // Once per schema version, not on every request
        if ($this->getSetting(CONTEXT_SITE, 'schemaVersion') === self::SCHEMA_VERSION) return;
        $migration = $this->getInstallMigration();
        try {
            $migration->up();
        } catch (\Throwable $e) {
            // Two first requests at the same moment: the other one created the tables
            if (!$migration->isInstalled()) throw $e;
        }
        $this->updateSetting(CONTEXT_SITE, 'schemaVersion', self::SCHEMA_VERSION, 'string');
    }

    /**
     * What a plan's signature is bound to: this server, this user, this
     * session. A signature from elsewhere does not start a run.
     * @param $request PKPRequest
     * @return string
     */
    public function getPlanKey($request) {
        $user = $request->getUser();
        return Config::getVar('security', 'salt') . '|' . ($user ? (int) $user->getId() : 0) . '|' . $request->getSession()->getId();
    }

    /**
     * @return RoleSynchronizerService
     */
    public function getService() {
        $this->import('classes.RoleSynchronizerService');
        return new RoleSynchronizerService($this);
    }

    /**
     * Is this user a site administrator? Nobody else may use the plugin.
     * @param $userId int
     * @return bool
     */
    public function isSiteAdmin($userId) {
        if (!$userId) return false;
        $roleDao = DAORegistry::getDAO('RoleDAO'); /* @var $roleDao RoleDAO */
        return (bool) $roleDao->userHasRole(CONTEXT_SITE, (int) $userId, ROLE_ID_SITE_ADMIN);
    }

    /**
     * The journals that can be the source: every journal but the given one
     * @param $excludeContextId int
     * @return array context id => name
     */
    public function getSourceJournals($excludeContextId) {
        $journals = array();
        $contexts = Application::getContextDAO()->getAll();
        while ($journal = $contexts->next()) {
            if ((int) $journal->getId() === (int) $excludeContextId) continue;
            $journals[(int) $journal->getId()] = $journal->getLocalizedName();
        }
        return $journals;
    }

    /**
     * Name of a role in the interface language
     * @param $roleId int
     * @return string
     */
    public function getRoleName($roleId) {
        static $keys = null;
        if ($keys === null) {
            AppLocale::requireComponents(LOCALE_COMPONENT_PKP_USER, LOCALE_COMPONENT_APP_COMMON);
            $keys = array(
                ROLE_ID_MANAGER => 'user.role.manager',
                ROLE_ID_SUB_EDITOR => 'user.role.subEditor',
                ROLE_ID_AUTHOR => 'user.role.author',
                ROLE_ID_REVIEWER => 'user.role.reviewer',
                ROLE_ID_ASSISTANT => 'user.role.assistant',
                ROLE_ID_READER => 'user.role.reader',
                ROLE_ID_SUBSCRIPTION_MANAGER => 'user.role.subscriptionManager',
            );
        }
        if (isset($keys[$roleId])) {
            $name = __($keys[$roleId]);
            if (strpos($name, '##') !== 0) return $name;
        }
        return __('plugins.generic.roleSynchronizer.role.unknown', array('id' => (int) $roleId));
    }

    /**
     * The texts the settings window's script shows
     * @return array short name => text ({$name} placeholders are filled in by the script)
     */
    protected function _getScriptTexts() {
        $names = array(
            'connection', 'noSource', 'noRoles', 'working',
            'previewSummary', 'previewNothing', 'previewShown', 'showMore',
            'colInclude', 'colSourceGroup', 'colRole', 'colTargetGroup', 'colInSource', 'colToAdd',
            'colName', 'colUsername', 'colGroup',
            'matchFirst', 'matchNone',
            'progress', 'resultDone', 'resultInvalid',
            'historyEmpty', 'colDate', 'colBy', 'colSource', 'colRoles', 'colAdded', 'colStatus', 'colActions',
            'statusRunning', 'statusInterrupted', 'statusCompleted', 'statusUndoing', 'statusUndone', 'statusPartlyUndone',
            'undoneBy', 'actionContinue', 'actionUndo',
            'undoSummary', 'undoKeptStage', 'undoKeptReview', 'undoGone', 'undoNothing', 'undoConfirm', 'undoStart', 'undoCancel',
            'undoProgress', 'undoDone', 'undoDoneKept',
        );
        $texts = array();
        foreach ($names as $name) $texts[$name] = __('plugins.generic.roleSynchronizer.js.' . $name);
        return $texts;
    }

    /**
     * The settings window: choose, preview, confirm; and the history
     * @param $request PKPRequest
     * @return JSONMessage
     */
    public function showSettings($request) {
        import('lib.pkp.classes.core.JSONMessage');
        $context = $request->getContext();
        $user = $request->getUser();
        if (!$context || !$user) {
            return new JSONMessage(false, __('plugins.generic.roleSynchronizer.error.noContext'));
        }
        if (!$this->isSiteAdmin($user->getId())) {
            return new JSONMessage(false, __('plugins.generic.roleSynchronizer.error.notAuthorized'));
        }

        try {
            $this->ensureSchema();
        } catch (\Throwable $e) {
            error_log('roleSynchronizer: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
            return new JSONMessage(false, __('plugins.generic.roleSynchronizer.error.failed'));
        }
        $basicRoles = $advancedRoles = array();
        foreach ($this->getService()->getRoles($context->getId()) as $roleId => $role) {
            if ($role['advanced']) $advancedRoles[$roleId] = $role['name'];
            else $basicRoles[$roleId] = $role['name'];
        }

        $dispatcher = $request->getDispatcher();
        $urls = array();
        foreach (array('preview', 'start', 'step', 'history', 'undoPreview', 'undoStart', 'undoStep') as $op) {
            $urls[$op] = $dispatcher->url($request, ROUTE_PAGE, null, 'roleSynchronizer', $op);
        }

        $templateMgr = TemplateManager::getManager($request);
        $templateMgr->assign(array(
            'rsCurrentJournalName' => $context->getLocalizedName(),
            'rsSourceJournals' => $this->getSourceJournals($context->getId()),
            'rsBasicRoles' => $basicRoles,
            'rsAdvancedRoles' => $advancedRoles,
            'rsManagerRoleId' => (int) ROLE_ID_MANAGER,
            'rsConfig' => json_encode(array(
                'urls' => $urls,
                'csrf' => $request->getSession()->getCSRFToken(),
                'managerRoleId' => (int) ROLE_ID_MANAGER,
                'texts' => $this->_getScriptTexts(),
            )),
        ));
        return new JSONMessage(true, $templateMgr->fetch($this->getTemplateResource('settings.tpl')));
    }
}
