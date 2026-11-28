<?php
/**
 * @file plugins/generic/roleSynchronizer/index.php
 *
 * Copyright (c) 2025-2026 OJS Services (ojs-services.com)
 * Distributed under the GNU GPL v3.
 *
 * @brief Wrapper for the Role Synchronizer plugin.
 */

require_once('RoleSynchronizerPlugin.inc.php');
return new RoleSynchronizerPlugin();
