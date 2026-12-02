# AGENTS.md

This file provides guidance to coding agents (Claude Code and others) when working with code in this repository.

## What This Repository Is

The **Dataverse plugin** — a PKP generic plugin for OJS and OPS that integrates the editorial workflow with a
[Dataverse](https://dataverse.org/) repository. Authors deposit research data alongside their manuscript
during submission; the dataset stays reachable through the whole workflow (peer review, editorial decisions)
and is linked to the published article/preprint.

It is developed by Lepidus Tecnologia and sponsored by SciELO. The canonical remote is Lepidus' GitLab;
GitHub is a mirror used for releases and the PKP Plugin Gallery.

The plugin is not runnable on its own: it must sit inside a host PKP application at
`plugins/generic/dataverse` (the directory **must** be named `dataverse`). Compatible application versions
are declared in `version.xml` and the README — check those rather than assuming.

## Commands

All commands run from the **host application root**, not from the plugin directory.

```bash
# Create/refresh the plugin's DB tables
php tools/upgrade.php upgrade

# All plugin unit tests
php lib/pkp/lib/vendor/phpunit/phpunit/phpunit --configuration lib/pkp/tests/phpunit.xml \
  plugins/generic/dataverse/tests

# A single test class
php lib/pkp/lib/vendor/phpunit/phpunit/phpunit --configuration lib/pkp/tests/phpunit.xml \
  plugins/generic/dataverse/tests/factories/JsonDatasetFactoryTest.php

# Front-end bundle (run inside plugins/generic/dataverse)
npm install
npm run build

# End-to-end tests (Playwright, run inside plugins/generic/dataverse)
npx playwright install chromium
npm run test:e2e
APP_ROOT=/path/to/ops BASE_URL=http://localhost:8001 npm run test:e2e
```

Tests that reach Dataverse read `DATAVERSE_URL`, `DATAVERSE_API_TOKEN` and `DATAVERSE_TERMS_OF_USE` from the
environment and hit a **real Dataverse instance** (e.g. `https://demo.dataverse.org/dataverse/<alias>`) — there is
no mock or fixture server. Without them the PHPUnit tests that need Dataverse are skipped locally and **fail** when
`CI` is set, and the Playwright suite refuses to start. In GitLab they are project CI variables.
`DATAVERSE_CUSTOM_REQUIRED_METADATA_URL` follows the same rules: it points to a collection on the
same server whose metadata blocks make `alternativeURL`, `dsDescriptionDate`, `PSRI1` and `PSRI2` required
(`customRequiredMetadataFields` on demo.dataverse.org), and it is not a secret, so `.gitlab-ci.yml` sets it.

The Playwright suite needs the application running with the reference dataset (`publicknowledge`, users `dbarnes`,
`eostrom` and, in OJS, the reviewer `jjanssen`), the `en` locale and the plugin tables created. It configures the
plugin and creates one submission per scenario through `tests/e2e/support/DataverseTestData.php`, a CLI script run
from the application root, so scenarios are independent and no database reset is needed between runs.

## Feature Surface

What the plugin actually does, in workflow order:

1. **Configuration** (`DataverseSettingsForm`, modal from the plugin list): Dataverse collection URL, API
   token, localized terms of use, localized additional instructions, and — OJS only — *when* the dataset gets
   published (`DATASET_PUBLISH_SUBMISSION_ACCEPTED` vs `DATASET_PUBLISH_SUBMISSION_PUBLISHED`). Saving
   validates the credentials against the live server.
2. **Submission wizard**: a "Research Data" upload section on the Files step (draft dataset files), dataset
   metadata fields on the Details/Editors step (subject, license, language, relation type, plus any fields the
   target collection marks as required), a data availability statement, and a summary of all of it on the
   Review step. Each of these adds its own `Submission::validateSubmit` rules.
3. **Deposit**: on the `SubmissionSubmitted` event, `DatasetDepositOnSubmission` creates the dataset in
   Dataverse (as a draft), uploads the draft files, and records a `DataverseStudy` linking the submission to
   the new persistent ID. It bails out silently unless three conditions hold: the publication's
   `dataStatementTypes` includes `DATA_STATEMENT_TYPE_DATAVERSE_SUBMITTED`, the assembled `Dataset` has at
   least one file, and it has a subject. A submission that "should have deposited but didn't" almost always
   failed one of these, not the API call. The other cause is a draft file whose temporary file is gone. Submission
   validation already rejects that case, so it only reaches the listener when the file disappears after validation:
   the factory then throws `MissingDepositFileException` instead of depositing the remaining files,
   `DatasetService::reportMissingDepositFile()` notifies the author and logs the file name in the submission history,
   and every draft record is kept, so the file can be replaced and deposited from the workflow.
4. **Workflow "Research data" panel**: a Publication menu item that lets you view/edit dataset metadata, add and
   delete files, publish, disassociate or delete the dataset, or associate the submission with a dataset that
   already exists in the configured collection or one of its subcollections (checked through the `isPartOf` chain of
   `returnOwners`, because the token usually reaches other collections too; servers older than Dataverse 6.2 ignore
   that parameter, so the collection tree is walked through `/api/dataverses/{id}/contents` instead) — and, when nothing has been deposited yet,
   upload research data and deposit it from the workflow.
5. **Data availability statement panel**: a Publication menu item holding a publication-level statement whose
   type is one of the
   `DataStatementService::DATA_STATEMENT_TYPE_*` constants (in manuscript / available in a repository /
   submitted to this Dataverse / available on demand / publicly unavailable), with URLs and reasons as needed.
6. **Peer review**: editors pick which data files reviewers may see when sending to external review
   (`SelectDataFilesForReviewForm`, stored on the submission as `selectedDataFilesForReview`); reviewers see
   those files in the review steps, optionally only after accepting the review.
7. **Editorial decisions** (`ProcessDataverseDecisionsActions` + decision-step forms): *external review* adds
   the file-selection step, *accept* can publish the dataset, *decline* offers to delete it.
8. **Publication**: on `Publication::publish` the dataset is published (when configured that way), and the
   public article/preprint page shows the dataset citation. Crossref deposits get a `relations` program with
   an `inter_work_relation` node (`relationship-type="isSupplementedBy"`), whose `identifier-type` is `doi`
   for datasets deposited by the plugin and `url` for externally hosted ones.
9. **Report**: a CSV report of submissions with research data, filtered by a submission or final decision date
   range, exposed as a report sub-plugin.
10. **Token expiration warning**: a scheduled task that emails site administrators, journal/server managers and
    the context contact address at fixed intervals (4, 3, 2 and 1 weeks, then 1 day) before the API token expires.

## Architecture

### Registration is gated

`DataversePlugin::register()` always registers `DataverseConfigurationDAO` and `CrossrefDispatcher`, but wires
the remaining dispatchers and the report sub-plugin only after passing three gates, in order:

1. `Application::isUnderMaintenance()` — returns early, nothing else is registered;
2. a non-null request context — site-level pages (admin area, site index) get no plugin behaviour;
3. `hasConfiguration($contextId)` — no Dataverse URL/token saved for that context, no hooks.

Any of the three explains a "the plugin does nothing" report; check them before suspecting the hooks
themselves. Gate 2 in particular means plugin code must not assume a context exists.

`CrossrefDispatcher` sits **outside** the gates on purpose: since 3.5 the Crossref deposit made from the DOIs
page is queued (`lib/pkp/jobs/doi/DepositSubmission`) and runs in the queue worker, where gate 2 would drop it
and the dataset relation would never reach the deposited XML. It therefore resolves everything it needs — the
context, the plugin's enabled state and the Dataverse configuration — from the `doi_data` DOIs of the deposit
XML instead of from the request, and is the one dispatcher that must keep working without a request context.
It is instantiated *after* the gated block, so a throw from its own `Hook::add()` calls cannot take the gated
dispatchers and the report sub-plugin down with it.

A fourth cause looks identical from the outside: `Hook::add()` throws for hooks listed in
`Hook::addUnsupportedHooks()`, and `PluginRegistry::register()` swallows the exception. Registration then stops
at whichever dispatcher raised it, so the dispatchers before it work and everything after it silently does not.
Cross-check new hook names against `lib/pkp/classes/core/PKPApplication.php` and confirm through the web
interface — a CLI run has no context, so gate 2 short-circuits before the gated dispatchers are registered.

### Dispatchers are the hook layer

Every hook registration lives in `classes/dispatchers/`. Each class extends `DataverseDispatcher`, whose
constructor calls the abstract `registerHooks()` — instantiating the class *is* registering it. The list of
dispatchers is hard-coded in `DataversePlugin::loadDispatcherClasses()`, so a new dispatcher must be added
there. Roughly one dispatcher per surface:

| Dispatcher | Surface |
| --- | --- |
| `DraftDatasetFilesDispatcher` | Wizard Files step — research data uploads before deposit |
| `DatasetMetadataDispatcher` | Wizard dataset metadata fields |
| `DataStatementDispatcher` | Data availability statement: publication schema, wizard, public page |
| `WorkflowDispatcher` | Loads the plugin's Vue bundle on the dashboard, where the workflow lives since 3.5 |
| `DatasetReviewDispatcher` | Research data shown to reviewers in the review steps |
| `DatasetInformationDispatcher` | Dataset citation on the public article/preprint page |
| `CrossrefDispatcher` | Dataset relation injected into Crossref export XML (`CrossrefXmlEditor`); registered outside the context gate |
| `DataverseEventsDispatcher` | Everything else: submission schema, API routing, decision steps, publish/delete deposit, component handlers, scheduled task |

`DataverseDispatcher` also provides `getApiUrl()`, used to hand plugin API endpoints to the JS.

### Dataverse API layer

`dataverseAPI/` is the only code that talks to Dataverse. `DataverseClient` is a thin factory for three action
classes — `DataverseCollectionActions`, `DatasetActions`, `DatasetFileActions` — each with an interface in
`actions/interfaces/` and all extending `DataverseActions`, which resolves server URL, API token and
collection alias from `DataverseConfigurationDAO` for the current context, uses the application's Guzzle
client, and caches expensive lookups (required metadata, licenses, root collection name) through
`CacheManager`. It builds both **Native API** (`/api/…`) and **SWORD v2**
(`/dvn/api/data-deposit/v1.1/swordv2/…`) URIs.

`new DataverseClient()` with no arguments is the request-scoped form and is what most callers use. Code that
runs without a request context must instead pass an explicit `DataverseConfiguration`, and should pass the
context id as well: it is what feeds the cache keys, so omitting it silently turns every cached lookup into a
live API call. The client hands the configuration, the context id and the Guzzle client down to every action
class it builds. Action classes that need a nested client of their own build it with
`DataverseActions::createDataverseClient()`, never `new DataverseClient()` — `DatasetActions::get()` hands one
to `JsonDatasetFactory` and `create()`/`update()` hand one to `NativeAPIDatasetPackager`, both of which read
the collection's required metadata. Skipping that is what makes a missing configuration blow up several calls
deep, and what lets a `MockHandler` in a test leak into a real HTTP request.

Every request goes through `DataverseActions::sendRequest()`, which sets a 5-second connection limit and a total
limit by operation (read 15 s, file download 60 s, dataset creation 30 s, file upload 60 s, other writes 30 s), overridable
through `[dataverse] <operation>_timeout` in `config.inc.php` (an integer from 1 to 300; `ConfigParser` has already turned
`on` into a boolean and `060` into octal 48, so only real integers are accepted) or by an explicit `timeout` option from
the caller. `nativeAPIRequest(..., false)` never reads the body. The API token (`X-Dataverse-key`) only goes to the
configured server's origin: an authenticated Native API request that Dataverse redirects elsewhere fails, because Guzzle
keeps custom headers across origins, and `nativeAPIDownload()` follows the redirects of a file download itself, streaming
into a write-only `sink` and sending the token only to that origin, since Dataverse sends downloads to the storage
(e.g. S3) with a 303. Once a download leaves that origin, every hop must be HTTPS to a host whose addresses are all
public (`FILTER_FLAG_GLOBAL_RANGE`, plus the IPv4 address embedded in a NAT64 `64:ff9b::/96` address; local-use NAT64
and 6to4 addresses are refused), so a redirect cannot make the server fetch an internal service. A host name is
resolved with separate A and AAAA queries (`dns_get_record()`, which ignores `/etc/hosts`) and the connection is pinned
to every checked address with `CURLOPT_RESOLVE`; an IP address is not pinned, since there is nothing to resolve. Behind a
proxy (`[proxy] https_proxy`, or the `https_proxy`/`all_proxy` environment variables libcurl reads) the host is still
resolved, checked and pinned; only a host the server cannot resolve is left to the proxy, unpinned, and never one listed
in `no_proxy` (environment or the client's `proxy.no`), because libcurl connects to those directly. Transport errors are logged only through that JSON line,
never with the Guzzle message, which carries the request URL and therefore the storage signature.

Failures throw `DataverseException`, logged as a JSON line with the operation and
`getFailureCategory()` (`timeout`, `connection`, `authentication` or `http`) and the HTTP status Dataverse returned, if any. A timeout means the outcome is unknown,
not that the operation failed. Callers are expected to catch it and degrade gracefully — an unreachable
Dataverse should produce a notice or a disabled tab, never a fatal error. A request that never reached Dataverse
(`DataverseException::wasNotSent()`) marks the server unreachable for that context for 5 minutes (`dataverse_unreachable`
in the cache, cleared when the settings are saved): meanwhile reads (`GET`, not downloads) fail at once with the
unavailable error instead of waiting for the connection limit on every page. Writes are still sent, and the first one
that succeeds clears the mark, but a file upload does not get that far: it polls the dataset's locks first, and that read
is refused. Only requests to the configured server's origin set or check the mark, so a storage host that a download is
redirected to cannot block Dataverse itself; refused reads are logged with the category `unreachable`. The
`Schema::get::submission` hook, which runs on almost every request, public pages included, reads only the names of the
collection's required fields, kept in the cache without expiry (`getRequiredMetadataFieldNames()`) and refreshed whenever
the required metadata is fetched; it reaches Dataverse only when that entry is missing. `packagers/NativeAPIDatasetPackager`
serializes a `Dataset` into the JSON the Native API expects; `search/DataverseSearchBuilder` builds search queries.

`DatasetFileActions::add()` polls the dataset's `Ingest` locks (up to 30 s, on the monotonic clock) before every upload,
because Dataverse rejects or mishandles an upload sent while it is still ingesting the previous file; a lock that
outlasts the wait, or a lock lookup that fails, stops the upload with a `DataverseException`. The wait never sends a
lock request with less than 1 ms left: Guzzle hands cURL whole milliseconds, and a 0 ms limit means no limit at all.
Dataverse also refuses to delete a dataset while it is locked (403 "Dataset cannot be edited due to dataset lock").

### Entities, factories, repositories

- `classes/entities/` — plain `DataObject`s (`Dataset`, `DatasetFile`, `DatasetAuthor`, `DatasetContact`,
  `DatasetIdentifier`, `DatasetRelatedPublication`, `DataverseCollection`, `DataverseResponse`). These mirror
  Dataverse's model and are **not** persisted locally.
- `classes/factories/` — build a `Dataset` from a source. `JsonDatasetFactory` from a Dataverse API response,
  `SubmissionDatasetFactory` from a submission (its constructor takes the `Submission` and an `$includeFiles` flag,
  false for the metadata preview of the workflow panel, which must not read the draft files; the publication is
  passed separately to `getDatasetRelatedPublication()`, and the draft-file repository is swappable via
  `setDraftDatasetFileRepo()` for tests). Both extend `DatasetFactory` and implement `sanitizeProps()`;
  `getDataset()` is final. New dataset sources should be new factories.
- `classes/dataverseStudy/` and `classes/draftDatasetFile/` — the only two locally persisted entities, each
  with `DAO` + `Repository`, reached through `classes/facades/Repo` (extends the application `Repo`, adding
  `Repo::dataverseStudy()` and `Repo::draftDatasetFile()`). Import the plugin's `Repo` facade whenever you
  touch a plugin repository — since it extends the application facade it covers core repositories too, so it
  is the safe default. (`NotifyDataverseTokenExpiration` imports `APP\facades\Repo` directly because it only
  uses core repositories.)

`DataverseStudy` is the local link between a submission and its deposited dataset (`persistentId`,
`persistentUri`, SWORD edit/statement URIs). `Repo::dataverseStudy()->getBySubmissionId()` returning null is
the canonical "this submission has no dataset" test, used all over the dispatchers. A dataset is linked to at most one
submission: `persistent_id` has a unique index (`UniquePersistentIdMigration`, which leaves it out and logs the
duplicates when an install already has some). The persistent ID is stored exactly as Dataverse stores it: the one
`create()` returns, or, on association, the one `DatasetActions::findInCurrentCollection()` rebuilds from the dataset
Dataverse found. Never rewrite it in another case: Dataverse before 6.5 looks a DOI up case-sensitively (a 404 makes
the workflow drop the association), and the Solr `parentIdentifier` filter of the report always does. Comparisons go
through `DataverseStudy::normalizePersistentId()` instead (`UPPER()` in SQL, because PostgreSQL compares text
case-sensitively), so a DOI typed or stored in another case is still recognised as the same dataset.

`DraftDatasetFile` is a file uploaded during the wizard but not yet deposited; its properties are described by
`schemas/draftDatasetFile.json`, loaded via the `Schema::get::draftDatasetFile` hook.

Despite the name, `DraftDatasetFilesValidator` does **not** validate that schema. It holds the wizard business rules,
also applied by `DatasetController` before a deposit from the workflow panel: `getMissingFileNames()` (a draft whose
temporary file is gone is reported by name, never deleted), `galleyContainsResearchData()` (compares galley files against
dataset files by size + MD5, to warn when research data was also uploaded as a manuscript file),
`datasetHasReadmeFile()` (a non-empty PDF or plain text file whose name has a readme keyword — `readme`, `leiame`,
`leia-me`, `leame` — not preceded by a letter, so `spreadmeasurements.csv` is not a README; Markdown is detected as
`text/plain`) and `datasetHasNonReadmeFile()`, which asks `ResearchDataFileValidator` whether any file carries research
data besides READMEs. The validator looks up each temporary file once per instance, so call sites share one instance.

`ResearchDataFileValidator` reads the stored bytes. ZIP-based documents (`xlsx`, `docx`, `ods`, …) are data by their
extension; any other ZIP (detected by signature) counts only through a non-empty regular member that is not a README,
inspecting at most its first 10,000 entries. Nested ZIPs and opaque packages (TAR, GZIP, RAR, 7z, BZIP2, XZ), alone or
inside a ZIP, never count, because their contents are not inspected — the rule ported from 3.4. Schema/field
validation belongs in the schema JSON and the component form classes, not here.

Both tables (`dataverse_studies`, `draft_dataset_files`) are created by
`classes/migrations/DataverseMigration`. `upgrade.xml` lists migrations applied to existing installs.

A third table, `dataverse_deposits` (`DepositMigration`, run from `DataverseMigration`), records one deposit operation
per submission: its state, a monotonic `revision`, the created persistent ID, the manifest of source files (id, name,
size, SHA-256) and the receipt of every confirmed upload. `DepositWorkflow` writes each intent before the remote call
— `reserved` → `creating` → `ready` ⇄ `uploading` → `finalizing` → `complete` — through `DepositRepository`, whose
transitions only succeed for the expected state and revision. A retry in `ready` sends the dataset metadata again
(`DatasetActions::update()`, so edits made after the interruption are kept), reuses the persistent ID and skips
uploaded files. `DatasetService::deposit()` builds the creation package (`DatasetActions::createPackage()`, which reads
the collection's required metadata) through the workflow's `prepareCreation` step, which runs only while the operation is
`reserved` and before it moves to `creating`, so a failure there never leaves the operation in `creating`. A retry whose file selection changed adopts it while still `reserved`; in `ready` it moves to `discarding`
before deleting the partial dataset (a 404 counts as deleted), so no other request can upload to it meanwhile, then
retires the operation and starts over, unless the Dataverse URL changed, which needs reconciliation. A request that
finds `discarding` repeats the deletion before anything else, since a lost response leaves its outcome unknown. A request that finds `creating` or `uploading` is refused, because a lost response does not prove
the mutation failed; those records are reconciled by hand (see the README). A 4xx response does prove it, and so does
a request that never reached Dataverse (cURL could not resolve the host or the proxy, connect, or finish the TLS
handshake, or timed out before the transfer started — `pretransfer_time` 0; the cURL errno of the handler context
decides, not the exception class: Guzzle raises `ConnectException` for timeouts and empty replies after the request was
sent too, and a plain `RequestException` for a proxy it could not resolve):
`DataverseException::wasRejected()` is true for both, and for every `UploadNotSentException`, which
`DatasetFileActions::add()` raises when the ingest wait fails or Dataverse rejects the upload. A rejected creation retires
the operation and a rejected upload moves it back from `uploading` to `ready`, so the cause can be fixed and the
deposit tried again; `DatasetService` reports those with the error from Dataverse (`error.datasetFileDeposit` or
`error.datasetDeposit`), and only failures that leave `creating` or `uploading` behind as `error.depositPending`.
Deleting or disassociating a dataset retires a `complete` operation, and so does finding that its dataset is gone from
Dataverse (`DatasetService::removeMissingDataset()`), so a new deposit or a manual association can follow; an
association is refused while any operation of the submission is not retired, and also when the persistent ID belongs to
an operation of another submission that is not retired: that deposit has not created its study yet, so only
`dataverse_deposits` knows the dataset is taken, and a retry would fail on the unique index or, after a new file
selection, delete the dataset in Dataverse.

### Services

`classes/services/` (`DatasetService`, `DatasetFileService`, `DataStatementService`) orchestrate API calls,
local persistence and side effects. The abstract `DataverseService` base gives them `registerEventLog()` and
`registerAndNotifyError()` — an error becomes a trivial notification for the user, a submission event log
entry, and an `error_log('Dataverse API error: …')` line. Keep that trio consistent when adding operations.

### Plugin REST API

Three endpoints under `api/v1/`: `draftDatasetFiles`, `datasets` and `dataverse`. None is registered through
the application's normal API routing — `DataverseEventsDispatcher::setupDataverseAPIHandlers()` intercepts the
request, matches the path, and installs the plugin handler. The JS calls them with URLs produced by
`DataverseDispatcher::getApiUrl()`.

All three are `PKPBaseController`s wrapped in the application's `APIHandler`, with roles declared per route
group. `draftDatasetFiles` (`DraftDatasetFileController`) serves the wizard's draft files; `datasets`
(`DatasetController`) is the dataset resource — get, edit, deposit, associate/disassociate, publish, delete,
plus files; `dataverse` (`DataverseController`) serves the two workflow panels their whole state in one
request (`GET researchData`, `GET dataStatement`).

Every route on the three controllers is scoped to a submission: they all require a `submissionId` query
parameter and run `SubmissionAccessPolicy`, and the dataset routes additionally check that the study belongs to
that submission. A `DataverseException` raised while assembling `researchData` is turned into an `error` string
in an otherwise-200 response, which the panel renders as a notice with a retry button — it is never a fatal.

Routes that change the dataset or the draft files also run the core `PublicationCanBeEditedPolicy`, so they follow
the same rule as editing the publication (`canEditPublication` in the workflow). Publishing or disassociating a
dataset, or associating an existing one, runs the core `StageRolePolicy` for managers and section editors without
recommend-only access: the users who can record the accept decision, which publishes the dataset too. For publishing
and disassociating that is broader than the panel's `canPublish`, which only shows those buttons to managers; the
associate button follows `canAssociate`, which `GET researchData` computes with the same policy
(`DatasetController::createEditorialDecisionPolicy()`). Authors never associate a dataset: the
plugin reaches Dataverse with the journal's token, so knowing a DOI in the collection would hand them someone else's
draft. A Dataverse file id received by a route is never trusted on its own: it
must be one of the files of the study's dataset, and the name used for the download or the event log comes from
Dataverse, not from the request. Reviewers, unless they are also assigned to the submission, only download the
files selected for review, and only after accepting the review when the context restricts reviewer file access;
otherwise declined reviewers keep the access the review grid gives them, as in the core.

### Front end

Vue 3 single file components live in `resources/js/` and are bundled by Vite into
`public/build/build.iife.js` (+ `build.css`), which `DataverseDispatcher::addPluginAssets()` registers on
backend pages. `resources/js/main.js` registers every component through `pkp.registry.registerComponent()`;
form fields are registered under the name their PHP `Field` subclass declares in `$component`. Run
`npm run build` **inside the plugin directory** after touching anything under `resources/js`, and commit the
generated `public/build` and `registry/uiLocaleKeysBackend.json` (the latter feeds `UITranslator`, which is
how locale keys used by `t()` reach the browser — `TemplateManager::setLocaleKeys()` is gone in 3.5).

The workflow panels are `DataverseResearchData.vue` and `DataverseDataStatement.vue`. They are hooked into the
workflow through `resources/js/workflowMenu.js`, which uses `pkp.registry.storeExtend('workflow', ...)` to
append two items to the `publication` menu (`getMenuItems`) and to render the matching component
(`getPrimaryItems`). Both dashboards — editorial and author — go through the same code, so the panels appear on
both. Dataset changes call `triggerDataChange()` (from `useDataChanged`) rather than reloading the page, so the
rest of the workflow picks up the publication's new data availability statement.

Publishing a dataset can be asynchronous: when the server runs a pre-publish workflow, `:publish` answers
`WORKFLOW_IN_PROGRESS` and the dataset stays a draft under a `Workflow` (or `finalizePublication`) lock until it is
released (about 30 s on demo.dataverse.org, and sometimes never). `GET researchData` reports that lock as
`datasetIsBeingPublished`, and after a publish the panel keeps reloading, for up to two minutes, while it is set.

There is no per-item badge with the research data file count: the 3.5 side menu overwrites `badge` and
computing the count would mean calling Dataverse before the menu is built.

Smarty templates live in `templates/`, stylesheets in `styles/`, and the PHP-side form / list-panel
definitions in `classes/components/` (`forms/`, `listPanel/`) — a UI change usually touches a component
class, a template, and an SFC together.

Two things bite when writing templates that the application compiles as Vue markup at runtime:

- expressions are evaluated against the component instance, not the global scope, so `pkp.const.X` does not
  resolve. Render the value from PHP instead (`assignDataStatementConstants()`) or put it in the page state.
- output appended through `Template::SubmissionWizard::Section` lands between the core template's
  `v-if`/`v-else-if` siblings. OPS injects its galleys section through the same hook, so the plugin registers
  its callback with `Hook::SEQUENCE_LAST` to keep that chain intact.

### Report sub-plugin

`report/DataverseReportPlugin` is a `ReportPlugin` registered from the main plugin's `register()`. Its page is a
legacy `Form` (`DataverseReportForm`, `templates/dataverseReport.tpl`) where the user picks a submitted-date or
final-decision-date range; submitting it streams the CSV built by `DataverseStatsReportBuilder` from the counts of
`DataverseReportService`, which filters submissions through `DataverseReportQueryBuilder`. The final decision is the
latest decision of the submission, ignoring the ones that keep it (sending to production and back, recommendations),
when that decision is an accept or a decline; in OPS, where there is no accept decision, it is the first posting date
(`MIN(date_published)`, so a new version does not move it) or that decline. Accepted counts exclude submissions whose
status is declined, so a submission declined after acceptance counts only as declined.

The deposit, deposit-error and publish-error counts look for the plugin's entries in the submission event log, only
those with `assoc_type` = submission. Those
entries are stored already translated in the user's locale, so the service matches the text that precedes the first
parameter of the message in every installed locale, and the bare locale key for entries written by older versions.

### Scheduled task

`classes/tasks/NotifyDataverseTokenExpiration`, registered through `DataversePlugin::registerSchedules()`
(`PKP\plugins\interfaces\HasTaskScheduler`), runs daily and emails when
today matches exactly 4, 3, 2 or 1 weeks — or 1 day — before the token expiry date reported by Dataverse.
Plugin schedules are only registered under the CLI runner, where there is no request context, so the task
iterates the contexts itself and builds `DataverseCollectionActions` with an explicit `DataverseConfiguration`
per context instead of going through `DataverseClient`.
Recipients are site administrators, the context's default manager user group, and the context contact address,
de-duplicated by email.

`emailTemplates.xml` installs `DATAVERSE_TOKEN_EXPIRATION` and `DATASET_DELETE_NOTIFICATION`, and the mailables
`classes/mail/mailables/DataverseTokenExpiration` and `DatasetDeleteNotification`, added through the `Mailer::Mailables`
hook, list them in Settings › Emails. Both emails take the subject and the body from the installed template, so edits
made there apply: the task sends the token template with `dataverseName` and `keyExpirationDate` (escaped by the
mailable), and the delete form of the workflow panel is prefilled with the delete template compiled with
`Mail::compileParams()`, as the core does for its own prefilled messages.

### Secrets

The API token is stored encrypted in the application database with the application key (`general.app_key`),
through `Crypt::encryptString()`. `DataverseConfigurationDAO` is the only place that encrypts (`insert()`) and
decrypts (`get()`); a token it cannot decrypt — rotated `app_key`, restored database — comes back as an empty
string, so the plugin degrades and the administrator can enter it again. The settings form writes through
`Plugin::updateSetting()` and therefore encrypts the token itself. It never renders the saved token: the field stays empty, and a blank
field keeps the saved token only while the Dataverse server is the same, so a changed URL cannot receive the old token
during validation. Without `app_key` the settings form renders
`missingAppKey.tpl`. Never log, echo, or write a decrypted token to a template.

Tokens from earlier versions (plaintext, or `base64:`-prefixed and encrypted with `security.api_key_secret` by
`DataEncryption`) are converted by `LaravelEncryptionMigration`. It runs from `DataverseMigration` because
`tools/upgrade.php` only runs a plugin's install migration — the plugin's `upgrade.xml` is executed solely when a new
plugin version is uploaded through the plugin gallery — and it reads `app_key` straight from `config.inc.php`, since
the 3.5 upgrade writes the key after the container has booted. Tokens it cannot convert are left untouched and
logged instead of aborting the application upgrade.

## Tests

`tests/` mirrors the source layout (`tests/factories/`, `tests/dataverseAPI/actions/`, `tests/dispatchers/`, …)
and runs under the PKP PHPUnit harness. The action classes take `(?DataverseConfiguration, ?Client, ?int $contextId)` — in that
order — precisely so tests can construct them without a request context: pass a hand-built
`DataverseConfiguration` first, and where a test exercises HTTP, a Guzzle `Client` backed by a `MockHandler`
second. Tests that only cover pure helpers pass a bare `Client` and never issue a request. Elsewhere
`DataverseClient` and the action classes are replaced with PHPUnit doubles. Response payloads and Crossref XML
live in `tests/fixtures/`, including `expected/` files for XML comparisons.

Since 3.5 nothing may be persisted against a hard-coded context id: `submissions` and `plugin_settings` have
foreign keys to the context table. Tests that touch the database create their own context through the
`CreatesTestContext` trait (`tests/helpers/`) and drop it in `tearDown`. The suite must pass on **both** OJS
and OPS, so tests never name an application-specific class directly — resolve the context DAO through
`Application::getContextDAO()` (or branch on `Application::get()->getName() === 'ojs2'`) instead of
`JournalDAO`/`Journal`. Running the suite in OPS only requires the plugin directory to be reachable at
`plugins/generic/dataverse` of the OPS installation (a symlink works) and `tools/upgrade.php upgrade` to have
created the plugin tables there.

Scenarios that used to be acceptance tests are integration tests without doubles, and the rule is: prefer
PHPUnit, and reach for Playwright only when the behaviour exists solely in the browser. `DataverseIntegrationFixture`
(`tests/helpers/`) gives them a real context, section, user, submission, temporary and submission files, and
registers the plugin exactly as a web request would (`mockRequest()` with the context path, then
`DataversePlugin::register()`), so gates, schemas and hooks are the production ones. Validation is exercised through
`Repo::submission()->validateSubmit()`, deposit through `Repo::submission()->submit()`, configuration through
`DataverseSettingsForm` fed by `$_POST` + `readInputData()`, and the workflow operations (update, delete, associate,
files) through `DatasetService`/`DatasetFileService` on a dataset the fixture deposits (`createDepositedSubmission()`)
and deletes again in `tearDown` (`deleteDatasetsFromDataverse()`). Plugin hooks, the request and its user are restored
between tests (`getMockedRegistryKeys()`), and the core publication/submission schemas are reloaded afterwards, so
these tests do not leak plugin behaviour into the rest of the suite.

`tests/e2e/` is the Playwright suite. Wizard steps are addressed by id (`details`, `files`, `contributors`,
`editors`, `review`) because their labels differ between applications (OPS calls `editors` "For Readers"), and
forward navigation goes through "Continue": step labels only open steps already visited. The wizard only refreshes
its `submission` state after an autosave when `dateSubmitted` is set, so the review panels that read
`submission.dataset*` show the new values only after a reload — the deposit scenario asserts them after one.

`workflow.spec.js` covers the two workflow panels. `DataverseTestData.php create-submission deposited` deposits the
dataset from the CLI (optionally in production, with `authorCanEdit: false` or a preset data statement), so each
scenario starts with its own dataset and the spec deletes it afterwards. The controller-only paths (deposit and
publish from the panel, the README check, the keyword payload of `FieldControlledVocab`) are covered there. The
publishing scenario **publishes a dataset for real** on every run: Dataverse only lets a superuser destroy a published
dataset, so each run leaves one published dataset per application in the test collection — a cost accepted to keep
that flow tested. The same scenario opens the public article/preprint page afterwards, so the dataset citation is
checked there without publishing another dataset.

`decisions.spec.js` covers the steps the plugin adds to editorial decisions, because the values a step sends with the
decision only exist in the browser: selecting the data files for reviewers (and what the reviewer then sees, with
the reviewer assigned through `DataverseTestData.php assign-reviewer`), deleting the dataset on decline, and
publishing it on acceptance. The acceptance scenario, OJS only, is the second one that **publishes a dataset for
real**. Scenarios that need another plugin configuration (publishing on acceptance, a collection with extra required
metadata) call `configurePlugin()` with options and restore the default configuration when they finish.

The metadata a collection requires beyond the plugin's own fields come from Dataverse at runtime, so their tests
point the plugin at `DATAVERSE_CUSTOM_REQUIRED_METADATA_URL`: `CollectionRequiredMetadataSubmissionTest` covers the
form fields, the validation by type and the wizard deposit, and Playwright covers the review step and the deposit
from the workflow panel, where `DatasetController` maps the request fields to the dataset.

A `DATE` field the collection requires is a native date input (`inputType: 'date'`) only while it is empty or holds a
full `YYYY-MM-DD` date. Dataverse also stores `YYYY` and `YYYY-MM`, and a date input shows those as empty while the
form still sends them back, so a dataset holding a partial date keeps a text input in the workflow panel.

## Release mechanics

Pushing a `v*` tag triggers `.github/workflows/generate-package.yml`, which **fails** unless:

- `version/application` in `version.xml` is `dataverse`;
- the tag, with the leading `v` stripped, is a **prefix of** `version/release` (the check is
  `[[ $release != $tag* ]]`). Tag `v3.4.5` passes for release `3.4.5.2`; tag `v3.4.5.2.1` fails;
- `version/date` equals the day the workflow runs.

Update `version.xml` (release **and** date) in the commit you tag. The generated tarball excludes `tests/`.
GitLab CI pulls shared job templates from Lepidus' `modelosparaintegracaocontinua` project.

## Conventions

- Namespaces are rooted at `APP\plugins\generic\dataverse\…` and mirror the directory layout.
- Locale files are gettext `.po` under `locale/<locale>/` (`locale.po`, `emails.po`) with keys prefixed
  `plugins.generic.dataverse.`. Add every new string to all shipped locales.
- User-facing behaviour changes should update `README.md` and its translations in `docs/`.
- The plugin runs on both OJS and OPS. Journal-only behaviour branches on
  `Application::get()->getName() == 'ojs2'` (see `DataverseSettingsForm` and the publish-timing setting), and
  article/preprint variants are registered side by side (`Templates::Article::Details` and
  `Templates::Preprint::Details`, `articlecrossrefxmlfilter::execute` and `preprintcrossrefxmlfilter::execute`).
  Anything added for one application should be considered for the other.
