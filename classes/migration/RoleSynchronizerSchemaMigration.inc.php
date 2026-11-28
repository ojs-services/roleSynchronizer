<?php
/**
 * @file plugins/generic/roleSynchronizer/classes/migration/RoleSynchronizerSchemaMigration.inc.php
 *
 * Copyright (c) 2025-2026 OJS Services (ojs-services.com)
 * Distributed under the GNU GPL v3.
 *
 * @class RoleSynchronizerSchemaMigration
 * @brief The plugin's own tables: one row per run, one row per assignment
 *  a run planned. OJS calls up() on install and on every upgrade, so it only
 *  creates what is missing.
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Capsule\Manager as Capsule;

class RoleSynchronizerSchemaMigration extends Migration {

    /**
     * Create the tables that do not exist yet
     */
    public function up() {
        if (!Capsule::schema()->hasTable('role_synchronizer_runs')) {
            Capsule::schema()->create('role_synchronizer_runs', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->bigIncrements('run_id');
                $table->bigInteger('target_context_id');
                $table->bigInteger('source_context_id');
                $table->bigInteger('user_id');
                $table->string('status', 20);
                $table->text('role_ids');
                $table->text('options');
                $table->integer('total')->default(0);
                $table->integer('added')->default(0);
                $table->integer('skipped')->default(0);
                $table->integer('removed')->default(0);
                $table->integer('kept')->default(0);
                $table->dateTime('date_started');
                $table->dateTime('date_updated');
                $table->dateTime('date_completed')->nullable();
                $table->bigInteger('undo_user_id')->nullable();
                // The last item the undo pass in progress has handled
                $table->bigInteger('undo_cursor')->default(0);
                $table->dateTime('date_undone')->nullable();
                $table->index(['target_context_id', 'status'], 'role_synchronizer_runs_target');
            });
        }
        if (!Capsule::schema()->hasTable('role_synchronizer_items')) {
            Capsule::schema()->create('role_synchronizer_items', function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->bigIncrements('item_id');
                $table->bigInteger('run_id');
                $table->bigInteger('user_id');
                $table->bigInteger('user_group_id');
                $table->bigInteger('source_user_group_id');
                $table->smallInteger('status')->default(0);
                $table->index(['run_id', 'status'], 'role_synchronizer_items_run');
            });
        }
    }

    /**
     * @return bool both tables are there
     */
    public function isInstalled() {
        return Capsule::schema()->hasTable('role_synchronizer_runs') && Capsule::schema()->hasTable('role_synchronizer_items');
    }

    /**
     * Remove the tables
     */
    public function down() {
        Capsule::schema()->dropIfExists('role_synchronizer_items');
        Capsule::schema()->dropIfExists('role_synchronizer_runs');
    }
}
