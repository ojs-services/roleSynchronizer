# Role Synchronizer tests

Not part of the package. Run them only on a **throw-away OJS 3.3 copy** with at least three journals; `seed.php` creates users and switches the plugin on and off.

| Script | Needs | What it checks |
|---|---|---|
| `matching-test.php` | nothing | User group matching and option cleaning. |
| `seed.php` | the copy (CLI) | Creates the test users and roles, writes `tests/local.json`. |
| `http-test.php` | the copy over HTTP | Rejections R1–R12 (answer and database), preview, run, repeat, history, undo. |

## Steps

```bash
php tests/matching-test.php

# in the copy: register the plugin, then seed
php lib/pkp/tools/installPluginVersion.php plugins/generic/roleSynchronizer/version.xml
php plugins/generic/roleSynchronizer/tests/seed.php <ojs root> <base url>
php plugins/generic/roleSynchronizer/tests/http-test.php

# large run: N more reviewers in the source journal
php plugins/generic/roleSynchronizer/tests/seed.php <ojs root> <base url> --bulk=10000
```

Journals: A = first journal (source), B = second (target, plugin on), C = third (plugin off).

`http-test.php` ends with the database of journal B as it found it (the run it makes is undone); the history rows stay.
