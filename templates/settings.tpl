{**
 * plugins/generic/roleSynchronizer/templates/settings.tpl
 *
 * Copyright (c) 2025-2026 OJS Services (ojs-services.com)
 * Distributed under the GNU GPL v3.
 *
 * Role Synchronizer: choose, preview, confirm; history and undo.
 *}
<div id="roleSynchronizerSettings" data-config="{$rsConfig|escape}">

	<div class="rs_tabs" role="tablist">
		<button type="button" class="rs_tab rs_tab_active" role="tab" aria-selected="true" data-view="copy">{translate key="plugins.generic.roleSynchronizer.tab.copy"}</button>
		<button type="button" class="rs_tab" role="tab" aria-selected="false" data-view="history">{translate key="plugins.generic.roleSynchronizer.tab.history"}</button>
	</div>

	{* ---- Copy ---- *}
	<div class="rs_view" data-view="copy">
		<p>{translate key="plugins.generic.roleSynchronizer.settings.description"}</p>
		<p><strong>{translate key="plugins.generic.roleSynchronizer.settings.currentJournal"}:</strong> {$rsCurrentJournalName|escape}</p>

		{if $rsSourceJournals|@count == 0}
			<div class="rs_notice rs_notice_error" role="alert">{translate key="plugins.generic.roleSynchronizer.settings.noSourceJournals"}</div>
		{else}
			<div class="rs_step" data-step="choose">
				<div class="rs_section">
					<label class="rs_label" for="rsSourceJournal">{translate key="plugins.generic.roleSynchronizer.settings.selectSource"}</label>
					<select id="rsSourceJournal" class="rs_select">
						<option value="">{translate key="plugins.generic.roleSynchronizer.settings.chooseJournal"}</option>
						{foreach from=$rsSourceJournals key=rsJournalId item=rsJournalName}
							<option value="{$rsJournalId|escape}">{$rsJournalName|escape}</option>
						{/foreach}
					</select>
				</div>

				<div class="rs_section">
					<span id="rsRolesLabel" class="rs_label">{translate key="plugins.generic.roleSynchronizer.settings.selectRoles"}</span>
					<div class="rs_box" role="group" aria-labelledby="rsRolesLabel">
						{foreach from=$rsBasicRoles key=rsRoleId item=rsRoleName}
							<label class="rs_check"><input type="checkbox" class="rs_role" value="{$rsRoleId|escape}"> {$rsRoleName|escape}</label>
						{foreachelse}
							<p class="rs_help">{translate key="plugins.generic.roleSynchronizer.settings.noBasicRoles"}</p>
						{/foreach}
					</div>
				</div>

				<details class="rs_section rs_advanced">
					<summary>{translate key="plugins.generic.roleSynchronizer.settings.advanced"}</summary>
					<div class="rs_box">
						{if $rsAdvancedRoles|@count}
							<p class="rs_warning">{translate key="plugins.generic.roleSynchronizer.settings.advancedRolesWarning"}</p>
							{foreach from=$rsAdvancedRoles key=rsRoleId item=rsRoleName}
								<label class="rs_check"><input type="checkbox" class="rs_role" value="{$rsRoleId|escape}"> {$rsRoleName|escape}{if $rsRoleId == $rsManagerRoleId} <span class="rs_tag">{translate key="plugins.generic.roleSynchronizer.settings.managerTag"}</span>{/if}</label>
							{/foreach}
							<hr>
						{/if}
						<label class="rs_check"><input type="checkbox" id="rsFirstGroup"> {translate key="plugins.generic.roleSynchronizer.settings.firstGroup"}</label>
						<p class="rs_help">{translate key="plugins.generic.roleSynchronizer.settings.firstGroupHelp"}</p>
						<label class="rs_check"><input type="checkbox" id="rsIncludeDisabled"> {translate key="plugins.generic.roleSynchronizer.settings.includeDisabled"}</label>
					</div>
				</details>

				<div class="rs_section">
					<button type="button" id="rsPreview" class="pkp_button" disabled>{translate key="plugins.generic.roleSynchronizer.settings.preview"}</button>
					<span class="rs_help">{translate key="plugins.generic.roleSynchronizer.settings.previewHelp"}</span>
				</div>
			</div>

			<div class="rs_step" data-step="preview" style="display: none;">
				<h3>{translate key="plugins.generic.roleSynchronizer.preview.title"}</h3>
				<p id="rsPreviewSummary" class="rs_summary"></p>
				<div id="rsMapping"></div>
				<div id="rsUsers"></div>

				<div id="rsConfirm" class="rs_box rs_confirm">
					<p>{translate key="plugins.generic.roleSynchronizer.preview.rules"}</p>
					<label class="rs_check"><input type="checkbox" id="rsConfirmed"> {translate key="plugins.generic.roleSynchronizer.preview.confirm"}</label>
					<div id="rsManagerConfirm" style="display: none;">
						<p class="rs_warning">{translate key="plugins.generic.roleSynchronizer.preview.managerWarning"}</p>
						<label class="rs_check"><input type="checkbox" id="rsConfirmedManager"> {translate key="plugins.generic.roleSynchronizer.preview.managerConfirm"}</label>
					</div>
				</div>

				<div class="rs_section">
					<button type="button" id="rsBack" class="pkp_button">{translate key="plugins.generic.roleSynchronizer.preview.back"}</button>
					<button type="button" id="rsStart" class="pkp_button submitFormButton" disabled>{translate key="plugins.generic.roleSynchronizer.preview.start"}</button>
				</div>
			</div>

			<div class="rs_step" data-step="run" style="display: none;">
				<h3>{translate key="plugins.generic.roleSynchronizer.run.title"}</h3>
				<progress id="rsProgress" class="rs_progress" value="0" max="1"></progress>
				<p id="rsProgressText" role="status" aria-live="polite"></p>
				<div class="rs_section" id="rsRunDone" style="display: none;">
					<button type="button" id="rsNew" class="pkp_button">{translate key="plugins.generic.roleSynchronizer.run.new"}</button>
					<button type="button" id="rsToHistory" class="pkp_button">{translate key="plugins.generic.roleSynchronizer.tab.history"}</button>
				</div>
			</div>
		{/if}

		<div id="rsMessage" class="rs_notice" role="alert" style="display: none;"></div>
	</div>

	{* ---- History ---- *}
	<div class="rs_view" data-view="history" style="display: none;">
		<p>{translate key="plugins.generic.roleSynchronizer.history.description"}</p>
		{* Above the list: the list can be long *}
		<div id="rsHistoryMessage" class="rs_notice" role="alert" style="display: none;"></div>
		<div id="rsUndo" class="rs_box rs_confirm" style="display: none;"></div>
		<div id="rsHistory"></div>
	</div>

	{literal}
	<script>
	(function($) {
		var $root = $('#roleSynchronizerSettings');
		var cfg = $root.data('config');
		if (!cfg || !cfg.urls) return;
		var t = cfg.texts;
		var preview = null;   // the last preview the server sent
		var excluded = [];    // source groups left out in the preview
		var busy = false;
		var managerNeeded = false; // the Journal Manager role is in the selection

		function fill(text, values) {
			return String(text).replace(/\{\$(\w+)\}/g, function(all, name) {
				return values && values[name] !== undefined ? values[name] : all;
			});
		}

		function post(op, data, retried) {
			data = data || {};
			data.csrfToken = cfg.csrf;
			var result = $.Deferred();
			$.ajax({url: cfg.urls[op], type: 'POST', dataType: 'json', data: data}).done(function(response) {
				// OJS renews the form token every hour; every answer brings the current one
				if (response && typeof response.csrfToken === 'string' && response.csrfToken) cfg.csrf = response.csrfToken;
				if (response && response.status) {
					result.resolve(response.content);
				} else if (response && response.csrfExpired && !retried) {
					post(op, data, true).done(result.resolve).fail(result.reject);
				} else {
					result.reject(response && typeof response.content === 'string' && response.content ? response.content : t.connection);
				}
			}).fail(function() {
				result.reject(t.connection);
			});
			return result.promise();
		}

		function message($box, ok, text) {
			if (text === null) { $box.hide(); return; }
			$box.removeClass('rs_notice_success rs_notice_error')
				.addClass(ok ? 'rs_notice_success' : 'rs_notice_error').text(text).show();
		}
		var $message = $root.find('#rsMessage');
		var $historyMessage = $root.find('#rsHistoryMessage');

		function table(headers) {
			var $table = $('<table class="rs_table"><thead><tr></tr></thead><tbody></tbody></table>');
			$.each(headers, function(i, header) { $table.find('thead tr').append($('<th scope="col">').text(header)); });
			return $table;
		}

		function row($table, cells) {
			var $row = $('<tr>');
			$.each(cells, function(i, cell) {
				var $cell = $('<td>');
				if (cell instanceof $) $cell.append(cell); else $cell.text(cell === null || cell === undefined ? '' : cell);
				$row.append($cell);
			});
			$table.find('tbody').append($row);
			return $row;
		}

		// ---- Tabs ----
		function showView(view) {
			$root.find('.rs_view').hide().filter('[data-view="' + view + '"]').show();
			$root.find('.rs_tab').each(function() {
				var active = $(this).data('view') === view;
				$(this).toggleClass('rs_tab_active', active).attr('aria-selected', active ? 'true' : 'false');
			});
			if (view === 'history') loadHistory();
		}
		$root.find('.rs_tab').on('click', function() { if (!busy) showView($(this).data('view')); });

		function showStep(step) {
			$root.find('.rs_step').hide().filter('[data-step="' + step + '"]').show();
		}

		// ---- Step 1: choose ----
		var $source = $root.find('#rsSourceJournal');
		var $roles = $root.find('.rs_role');
		var $previewButton = $root.find('#rsPreview');

		function selectedRoles() {
			return $roles.filter(':checked').map(function() { return $(this).val(); }).get();
		}

		function selection() {
			return {
				sourceJournalId: $source.val(),
				selectedRoles: selectedRoles(),
				firstGroup: $root.find('#rsFirstGroup').is(':checked') ? 1 : 0,
				includeDisabled: $root.find('#rsIncludeDisabled').is(':checked') ? 1 : 0,
				excludedGroups: excluded
			};
		}

		function refreshPreviewButton() {
			$previewButton.prop('disabled', busy || !($source.val() && selectedRoles().length));
		}
		$source.on('change', refreshPreviewButton);
		$roles.on('change', refreshPreviewButton);

		// ---- Step 2: preview ----
		function loadPreview() {
			if (!$source.val()) { message($message, false, t.noSource); return; }
			if (!selectedRoles().length) { message($message, false, t.noRoles); return; }
			busy = true;
			refreshPreviewButton();
			message($message, true, t.working);
			post('preview', selection()).done(function(content) {
				preview = content;
				message($message, null, null);
				renderPreview();
				showStep('preview');
			}).fail(function(text) {
				message($message, false, text);
			}).always(function() {
				busy = false;
				refreshPreviewButton();
			});
		}
		$previewButton.on('click', function() { excluded = []; loadPreview(); });

		function renderPreview() {
			$root.find('#rsPreviewSummary').text(preview.total
				? fill(t.previewSummary, {users: preview.users, assignments: preview.total})
				: t.previewNothing);

			var $mapping = table([t.colInclude, t.colSourceGroup, t.colRole, t.colTargetGroup, t.colInSource, t.colToAdd]);
			$.each(preview.mapping, function(i, group) {
				var $check = $('<input type="checkbox" class="rs_group">').val(group.sourceGroupId)
					.attr('aria-label', group.sourceName)
					.prop('checked', group.match !== 'none' && !group.excluded)
					.prop('disabled', group.match === 'none');
				var target = group.match === 'none' ? t.matchNone
					: (group.match === 'first' ? fill(t.matchFirst, {group: group.targetName}) : group.targetName);
				var $row = row($mapping, [$check, group.sourceName, group.roleName, target, group.inSource, group.toAdd]);
				if (group.match !== 'same') $row.addClass('rs_row_warn');
			});
			$root.find('#rsMapping').empty().append($mapping);

			$root.find('#rsUsers').empty();
			if (preview.total) {
				$root.find('#rsUsers').append(table([t.colName, t.colUsername, t.colGroup]), $('<p class="rs_help" id="rsShown">'),
					$('<button type="button" class="pkp_button" id="rsMore">').text(t.showMore));
				appendUsers(preview.items);
			}

			managerNeeded = $.inArray(String(cfg.managerRoleId), selectedRoles()) !== -1;
			$root.find('#rsManagerConfirm').toggle(managerNeeded);
			$root.find('#rsConfirm').toggle(preview.total > 0);
			$root.find('#rsConfirmed, #rsConfirmedManager').prop('checked', false);
			refreshStartButton();
		}

		function appendUsers(items) {
			var $table = $root.find('#rsUsers table');
			$.each(items, function(i, item) { row($table, [item.name, item.username, item.group]); });
			var shown = $table.find('tbody tr').length;
			$root.find('#rsShown').text(fill(t.previewShown, {shown: shown, total: preview.total}));
			$root.find('#rsMore').toggle(shown < preview.total);
		}

		$root.on('click', '#rsMore', function() {
			var $button = $(this).prop('disabled', true);
			var data = selection();
			data.offset = $root.find('#rsUsers tbody tr').length;
			post('preview', data).done(function(content) {
				if (content.signature !== preview.signature) { loadPreview(); return; }
				appendUsers(content.items);
			}).fail(function(text) {
				message($message, false, text);
			}).always(function() { $button.prop('disabled', false); });
		});

		$root.on('change', '.rs_group', function() {
			excluded = $root.find('.rs_group').not(':checked').not(':disabled').map(function() { return $(this).val(); }).get();
			loadPreview();
		});

		function refreshStartButton() {
			$root.find('#rsStart').prop('disabled', busy || !preview || !preview.total
				|| !$root.find('#rsConfirmed').is(':checked')
				|| (managerNeeded && !$root.find('#rsConfirmedManager').is(':checked')));
		}
		$root.find('#rsConfirmed, #rsConfirmedManager').on('change', refreshStartButton);
		$root.find('#rsBack').on('click', function() { if (!busy) { message($message, null, null); showStep('choose'); } });

		// ---- Step 3: run ----
		var $progress = $root.find('#rsProgress');
		var $progressText = $root.find('#rsProgressText');

		function runSteps(runId) {
			post('step', {runId: runId}).done(function(state) {
				var done = state.total - state.pending;
				$progress.attr('max', Math.max(1, state.total)).val(done);
				if (state.finished) {
					busy = false;
					$progressText.text(fill(t.resultDone, {added: state.added, skipped: state.skipped})
						+ (state.invalid ? ' ' + fill(t.resultInvalid, {invalid: state.invalid}) : ''));
					$root.find('#rsRunDone').show();
				} else {
					$progressText.text(fill(t.progress, {done: done, total: state.total}));
					runSteps(runId);
				}
			}).fail(function(text) {
				busy = false;
				message($message, false, text);
				$root.find('#rsRunDone').show();
			});
		}

		function beginRun(runId, total) {
			busy = true;
			showView('copy');
			showStep('run');
			message($message, null, null);
			$root.find('#rsRunDone').hide();
			$progress.attr('max', Math.max(1, total)).val(0);
			$progressText.text(fill(t.progress, {done: 0, total: total}));
			runSteps(runId);
		}

		$root.find('#rsStart').on('click', function() {
			if (busy || !preview) return;
			busy = true;
			refreshStartButton();
			var data = selection();
			data.signature = preview.signature;
			data.confirmed = $root.find('#rsConfirmed').is(':checked') ? 1 : 0;
			data.confirmedManager = $root.find('#rsConfirmedManager').is(':checked') ? 1 : 0;
			post('start', data).done(function(content) {
				beginRun(content.runId, content.total);
			}).fail(function(text) {
				busy = false;
				message($message, false, text);
				refreshStartButton();
			});
		});

		$root.find('#rsNew').on('click', function() {
			preview = null;
			excluded = [];
			$roles.prop('checked', false);
			$source.val('');
			message($message, null, null);
			refreshPreviewButton();
			showStep('choose');
		});
		$root.find('#rsToHistory').on('click', function() { showView('history'); });

		// ---- History ----
		var statusTexts = {
			running: t.statusRunning, interrupted: t.statusInterrupted, completed: t.statusCompleted,
			undoing: t.statusUndoing, undone: t.statusUndone, partlyUndone: t.statusPartlyUndone
		};

		function loadHistory() {
			var $history = $root.find('#rsHistory').text(t.working);
			$root.find('#rsUndo').hide().empty();
			post('history', {}).done(function(content) {
				$history.empty();
				if (!content.runs.length) { $history.append($('<p>').text(t.historyEmpty)); return; }
				var $table = table([t.colDate, t.colBy, t.colSource, t.colRoles, t.colAdded, t.colStatus, t.colActions]);
				$.each(content.runs, function(i, run) {
					var status = statusTexts[run.status] || run.status;
					if (run.undoUser && run.dateUndone) status += ' (' + fill(t.undoneBy, {user: run.undoUser, date: run.dateUndone}) + ')';
					var $actions = $('<span>');
					if (run.canContinue) {
						$actions.append($('<button type="button" class="pkp_button">').text(t.actionContinue).on('click', function() {
							if (!busy) beginRun(run.runId, run.total);
						}));
					}
					if (run.canUndo) {
						$actions.append(' ', $('<button type="button" class="pkp_button">').text(t.actionUndo).on('click', function() {
							if (!busy) previewUndo(run);
						}));
					}
					row($table, [run.date, run.user, run.source, run.roles, run.added + ' / ' + run.total, status, $actions]);
				});
				$history.append($table);
			}).fail(function(text) {
				$history.empty();
				message($historyMessage, false, text);
			});
		}

		// ---- Undo ----
		function previewUndo(run) {
			var $undo = $root.find('#rsUndo').empty().text(t.working).show();
			message($historyMessage, null, null);
			if ($undo[0].scrollIntoView) $undo[0].scrollIntoView({block: 'nearest'});
			post('undoPreview', {runId: run.runId}).done(function(plan) {
				$undo.empty();
				$undo.append($('<p class="rs_summary">').text(plan.removable
					? fill(t.undoSummary, {date: run.date, removable: plan.removable})
					: t.undoNothing));
				var $list = $('<ul>');
				if (plan.stage) $list.append($('<li>').text(fill(t.undoKeptStage, {count: plan.stage})));
				if (plan.review) $list.append($('<li>').text(fill(t.undoKeptReview, {count: plan.review})));
				if (plan.gone) $list.append($('<li>').text(fill(t.undoGone, {count: plan.gone})));
				if ($list.children().length) $undo.append($list);

				var $confirm = $('<input type="checkbox">');
				var $start = $('<button type="button" class="pkp_button submitFormButton" disabled>').text(t.undoStart);
				var $cancel = $('<button type="button" class="pkp_button">').text(t.undoCancel);
				$confirm.on('change', function() { $start.prop('disabled', !$confirm.is(':checked')); });
				$cancel.on('click', function() { if (!busy) $undo.hide().empty(); });
				$start.on('click', function() {
					if (busy) return;
					busy = true;
					$start.prop('disabled', true);
					post('undoStart', {runId: run.runId, confirmed: 1}).done(function() {
						$undo.empty().append($('<p role="status" aria-live="polite">').text(fill(t.undoProgress, {removed: 0})));
						undoSteps(run.runId, $undo);
					}).fail(function(text) {
						busy = false;
						message($historyMessage, false, text);
					});
				});
				$undo.append($('<label class="rs_check">').append($confirm, ' ', document.createTextNode(t.undoConfirm)),
					$('<div class="rs_section">').append($cancel, ' ', $start));
			}).fail(function(text) {
				$undo.hide().empty();
				message($historyMessage, false, text);
			});
		}

		function undoSteps(runId, $undo) {
			post('undoStep', {runId: runId}).done(function(state) {
				if (state.finished) {
					busy = false;
					loadHistory();
					message($historyMessage, true, state.kept
						? fill(t.undoDoneKept, {removed: state.removed, kept: state.kept})
						: fill(t.undoDone, {removed: state.removed}));
				} else {
					$undo.find('p').text(fill(t.undoProgress, {removed: state.removed}));
					undoSteps(runId, $undo);
				}
			}).fail(function(text) {
				busy = false;
				loadHistory();
				message($historyMessage, false, text);
			});
		}

		refreshPreviewButton();
	})(jQuery);
	</script>
	<style>
	#roleSynchronizerSettings .rs_tabs { border-bottom: 1px solid #ddd; margin-bottom: 15px; }
	#roleSynchronizerSettings .rs_tab { background: none; border: 0; border-bottom: 3px solid transparent; padding: 8px 14px; font: inherit; cursor: pointer; color: inherit; }
	#roleSynchronizerSettings .rs_tab_active { border-bottom-color: #006798; font-weight: 700; }
	#roleSynchronizerSettings .rs_tab:focus { outline: 2px solid #006798; outline-offset: -2px; }
	#roleSynchronizerSettings .rs_section { margin-bottom: 15px; }
	#roleSynchronizerSettings .rs_label { display: block; font-weight: 700; margin-bottom: 5px; }
	#roleSynchronizerSettings .rs_select { max-width: 400px; width: 100%; padding: 6px; }
	#roleSynchronizerSettings .rs_box { border: 1px solid #ddd; padding: 12px 15px; border-radius: 4px; background-color: #f9f9f9; }
	#roleSynchronizerSettings .rs_check { display: block; margin-bottom: 6px; }
	#roleSynchronizerSettings .rs_check input { margin-right: 5px; }
	#roleSynchronizerSettings .rs_advanced summary { cursor: pointer; font-weight: 700; margin-bottom: 8px; }
	#roleSynchronizerSettings .rs_help { color: #555; font-size: 0.9em; margin: 4px 0 10px; }
	#roleSynchronizerSettings .rs_warning { color: #721c24; font-weight: 700; margin: 0 0 8px; }
	#roleSynchronizerSettings .rs_tag { background: #f8d7da; color: #721c24; border-radius: 3px; padding: 1px 6px; font-size: 0.85em; }
	#roleSynchronizerSettings .rs_summary { font-weight: 700; }
	#roleSynchronizerSettings .rs_confirm { margin: 15px 0; }
	#roleSynchronizerSettings .rs_table { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
	#roleSynchronizerSettings .rs_table th,
	#roleSynchronizerSettings .rs_table td { border-bottom: 1px solid #ddd; padding: 6px 8px; text-align: left; vertical-align: top; }
	#roleSynchronizerSettings .rs_row_warn td { background-color: #fff8e1; }
	#roleSynchronizerSettings .rs_progress { width: 100%; height: 18px; }
	#roleSynchronizerSettings .rs_notice { padding: 10px; border-radius: 4px; margin-top: 15px; }
	#roleSynchronizerSettings .rs_notice_success { background-color: #d4edda; border: 1px solid #c3e6cb; color: #155724; }
	#roleSynchronizerSettings .rs_notice_error { background-color: #f8d7da; border: 1px solid #f5c6cb; color: #721c24; }
	</style>
	{/literal}
</div>
