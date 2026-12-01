# ORServices (sarapis/orservices)

Laravel Open Referral (HSDS) services directory. Hub workspace `ORServices`, vault note
`~/vault/workspaces/ORServices.md` (hosting, deploy and DNS facts live there, not here).

## Stack
- Laravel 13, PHP ^8.4 (box runs 8.4.27), MariaDB 10.11 in production. Blade views, no SPA.
- Imports: `maatwebsite/excel` import classes in `app/Imports` (each declares `REQUIRED_COLUMNS`).
  Import data sources (Airtable v2/v3, HSDS zip, zip API) run through `App\Services\DataSourceSync`,
  used by both `ImportController::importData` and the hourly `AutoSync:data` command.
  Rule: check everything (token, download, every file's columns) **before** deleting data.
- Uploads go through `App\Services\SafeUpload` (extension allowlist, safe zip extraction).

## Tests (offline, never against a real DB)
```bash
composer install
vendor/bin/phpunit --testsuite Unit,Smoke
```
In-memory SQLite (see `phpunit.xml`). `tests/Feature/ExampleTest` is an old failing test
(no migrations); ignore it. `php artisan route:list` needs MySQL, so grep `routes/web.php`.

## Branches and deploys
- `master` is the default branch and PR base. Other remote branches (`v*`, `production`,
  `manyc`, `development`, dependabot) are historical.
- **The live site (resources.mutualaid.nyc) runs `sarapis/orservices-manyc`, not this repo.**
  Fixes here usually need porting there.
- `.github/workflows/master_orservices-test.yml` (2022) targets an Azure web app
  `orservices-test` that no longer exists (its hostname is NXDOMAIN). Every push to `master`
  runs it and it fails in seconds on deprecated actions; it deploys nothing.
- Never merge, deploy or touch the production box without Devin's go-ahead.
