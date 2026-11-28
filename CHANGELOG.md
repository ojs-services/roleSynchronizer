# Changelog

## 1.1.0.1 — 2026-11-28 — OJS 3.3

Documentation only; the code is the same as 1.1.0.0.

- README and CHANGELOG wording.

## 1.1.0.0 — 2026-11-27 — OJS 3.3

**Security release. Do not use 1.0.0.0: update to 1.1.0.1 or later, or disable the plugin.**

Version 1.0.0.0 was missing an access check. The plugin has been rewritten.

- **Only a site administrator can use the plugin.** The Settings link is shown to site administrators only, and every request is checked on the server (role, POST, form token).
- **Preview before anything is written.** The preview shows which user group of the source journal goes to which user group of this journal, how many users are in each, and the list of people who will get a role. A group can be left out in the preview.
- **Confirmation.** The run starts only after the preview is confirmed, and only if the users and groups are still the ones the preview showed. The requests carry no user ids; who gets which role is worked out on the server.
- **Users go to the same user group** (Copyeditor to Copyeditor), matched by the default name, the name or the abbreviation. A group with no match is skipped. "Add to the first group of the role" is an option under Advanced, off by default.
- **Safe defaults.** Reviewer, Author and Reader are offered directly; editorial roles are under Advanced with a warning. Copying the Journal Manager role needs a second confirmation. The site administrator role can never be copied. Disabled user accounts are left out unless asked for.
- **Only adds.** Existing roles are never changed or removed. Running the same copy again adds nothing.
- **History and undo.** Every run is recorded: who, when, from which journal, which roles, how many. A run can be undone; the undo removes only what that run added and leaves users who have since been assigned to a submission or a review.
- **Large journals.** Roles are written 200 at a time with a progress bar; only one run works in a journal at a time; a run that stopped can be continued within 24 hours, or undone. A user or a user group removed or disabled after the preview is not added and is reported apart.
- All texts are translated (English, Turkish). In any other interface language the plugin's texts appear in English instead of raw keys. After an update the texts always come from the new language files.
- Two tables of the plugin's own (`role_synchronizer_runs`, `role_synchronizer_items`) keep the history. They are created on install or upgrade.
- `version.xml` names the OJS line the package is for (3.3.0.x). The main class file is now `RoleSynchronizerPlugin.inc.php`, the Turkish README is `README_TR.md`. LICENSE file added.

## 1.0.0.0 — 2025-08-10 — OJS 3.3

- First release. **Withdrawn: see the security note above.**
