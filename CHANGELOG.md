# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [4.11.0] - 2026-12-04

### Added

- New submodule `fake_soda_scs_manager` for frontend development: it
  answers every service call of the Manager (Keycloak, Nextcloud, Drive
  mounter, triplestore, WebProtégé, Portainer, JupyterHub, WissKI, SQL)
  with fake data inside Drupal, so projects and applications can be
  created, viewed and deleted without real services. No request leaves the
  site. **It installs only where the environment variable
  `FAKE_SODA_SCS_MANAGER_ALLOWED` is `1`; never enable it on a production
  site.**

## [4.10.0] - 2026-12-02

### Changed

- Application details now present general information and endpoint access in
  aligned rows, with keyboard-accessible controls to show and copy credentials.

### Fixed

- When Keycloak does not store the Nextcloud login name (a realm User
  Profile without the attribute and without unmanaged attributes), the
  Manager no longer counts that as success: it logs which attribute was
  dropped, logs why a Drive is not mounted, and the WissKI wizard asks the
  user to contact the administrator instead of "try again in a few
  minutes". `drush scs:check` reports such a realm. When only the check
  itself fails (Keycloak does not answer the read-back), a warning says so
  and the attributes count as stored.
  Related: [#3643142](https://www.drupal.org/project/soda_scs_manager/issues/3643142).
- "Open WebProtégé" no longer ends in a 404 when WebProtégé runs without
  single sign-on: the link then opens WebProtégé with its own login.
  `drush scs:check` has a new row "WebProtégé single sign-on" that warns
  when the OIDC login of WebProtégé is off, and says why when it could not
  check; the link logs that case as a notice.
  Related: [#3643146](https://www.drupal.org/project/soda_scs_manager/issues/3643146).
- "Use OIDC Bearer token for Nextcloud" has one default (on) in the
  settings form, the code and new installs. Before, the form showed it on
  while the code treated an unsaved setting as off, and WissKI creation
  failed with "Your Nextcloud account is not connected". Update 11045
  stores "off" on existing sites that never saved the setting, so they keep
  their behaviour; turn it on in the settings once Bearer validation is set
  up. A refused WissKI creation is now logged with the reason.
  Related: [#3643127](https://www.drupal.org/project/soda_scs_manager/issues/3643127).
- The create-project wizard shows errors that belong to no field (for
  example "Your Nextcloud account is not connected") at the application
  step, before the project is created, whatever the theme prints. When an
  application cannot be created, the wizard still creates the others and
  names the reason for each one that failed.
  Related: [#3643126](https://www.drupal.org/project/soda_scs_manager/issues/3643126).
- When the connection drops while the wizard creates an application (a
  WissKI takes long), the wizard asks the server whether the application
  exists before it reports it as not created. A WissKI still being created
  does not count yet. If it is not there yet, the wizard says the server may
  still finish it and asks the user to check the project page instead of
  adding it again.
  Related: [#3643128](https://www.drupal.org/project/soda_scs_manager/issues/3643128).
- The settings form and the config schema give the route examples the code
  really uses: Keycloak clients `/{clientUuid}`, OpenGDB user creation
  `/{userId}` and token `/api-token-auth/`, Docker API
  `/{endpointId}/docker`, Portainer stacks `/api/stacks` and
  `/create/standalone/repository`. New installs get these routes as
  defaults. A DBMS management host without scheme gets `https://`, so
  "Open" on a database no longer leads to a 404.
  Related: [#3643137](https://www.drupal.org/project/soda_scs_manager/issues/3643137).
- The "Open …" links of applications follow a settings change right away;
  their redirects are no longer cached.
  Related: [#3643138](https://www.drupal.org/project/soda_scs_manager/issues/3643138).
- Triplestore cards and the component list no longer offer an "Open" or
  "Show" link that ends in "Access denied"; triplestores have no service
  page to open. Their details stay reachable through "Details".
  Related: [#3643143](https://www.drupal.org/project/soda_scs_manager/issues/3643143).
- Visitors who are not logged in and open the front page or another
  manager page are sent to the login page and come back to that page
  afterwards, instead of getting "Access denied". Scripts and JSON requests
  still get the 403.
  Related: [#3643140](https://www.drupal.org/project/soda_scs_manager/issues/3643140).
- When an invitation names someone who has no account, the message now
  adds that a person whose registration was approved can be invited after
  their first login. It is the same for every unknown name, so it does not
  reveal who registered.
  Related: [#3643141](https://www.drupal.org/project/soda_scs_manager/issues/3643141).
- Snapshots and restores work on a Docker host that never had the helper
  image: when Docker answers "No such image", the Manager pulls it once and
  tries again. A failed pull is logged with its cause. The image name is
  one constant now (`SodaScsContainerHelpers::HELPER_IMAGE`).
  Related: [#3643130](https://www.drupal.org/project/soda_scs_manager/issues/3643130).
- When a helper container (snapshot restore, demo import) fails or times
  out, the error and the log entry now include the last lines it printed,
  read before the container is removed.
  Related: [#3643131](https://www.drupal.org/project/soda_scs_manager/issues/3643131).
- A failed snapshot no longer leaves an invisible snapshot entity, managed
  file entries and the files of the attempt behind; only the directory of
  that attempt is removed, other snapshots with the same name stay.
  Related: [#3643129](https://www.drupal.org/project/soda_scs_manager/issues/3643129).
- `drush scs:check` compares the snapshot host path that helper containers
  bind with the mount of the Manager container and names the value to set
  when `snapshotHostPath` is missing or wrong.
  Related: [#3643133](https://www.drupal.org/project/soda_scs_manager/issues/3643133).
- Without `SCS_DEMO_ACCOUNT_EMAIL` the account `scs_demo` gets the address
  `scs-demo@scs-demo.invalid` instead of none, so admins can sign in as
  `scs_demo`; Keycloak stopped such a login at "Update Account
  Information". A `.invalid` address can never receive a password reset.
  Related: [#3643139](https://www.drupal.org/project/soda_scs_manager/issues/3643139).
- "Use as demo project" and the renames of user demo projects now point the
  project's WissKIs at the renamed Team Folder, as the project edit form
  does. Before, the WissKI kept the old folder path and could not start
  again, so "Build new version" failed. This happens right away also when
  the project is handed to `scs_demo` afterwards, so a failed handover does
  not leave the WissKI on the old folder; the WissKI then restarts twice.
  Related: [#3643136](https://www.drupal.org/project/soda_scs_manager/issues/3643136).
- The demo job runner reads a project from the database before it hands it
  to `scs_demo` or applies a demo version, so a rename that happened while
  the runner was busy is seen; the handover no longer looks for the Team
  Folder under the old project name.
  Related: [#3643134](https://www.drupal.org/project/soda_scs_manager/issues/3643134).
- Renaming a project (edit form, "Use as demo project", demo projects) now
  renames its WebProtégé project too. Saving the project edit form no
  longer unlinks applications that have no checkbox there (triplestore,
  WebProtégé, applications of other members).
  Related: [#3643135](https://www.drupal.org/project/soda_scs_manager/issues/3643135).
- `drush help scs:demo-import` names the `.sha256` file that must lie next
  to the archive. While a demo WissKI installs, the install check no longer
  writes an error entry for every "not finished yet".
  A demo job whose WissKI restore runs longer than the database's
  `wait_timeout` no longer fails with "MySQL server has gone away".
  Related: [#3643147](https://www.drupal.org/project/soda_scs_manager/issues/3643147).

## [4.9.1] - 2026-11-30

### Fixed

- The Files section of a project page connects Drive again: it checks the
  connection, shows the result and "Connect Drive" starts the connection.
  Since 3.1.0 it stayed on "Checking connection…" and showed a "Nextcloud
  connection" box whose buttons did nothing. When the check finds a
  connection, the page reloads once and shows the project folder activity.
  After a failed Drive SSO connection, the Manager waits a minute before it
  asks Nextcloud again, and the log entry of the failure names the user.
  Related: [#3642755](https://www.drupal.org/project/soda_scs_manager/issues/3642755).
- A stored Drive app password is no longer deleted when Nextcloud is in
  maintenance mode, times out or cannot be reached. Only a rejection by
  Nextcloud (401, 403) removes it, so Drive works again on its own after a
  Nextcloud upgrade.
  Related: [#3642751](https://www.drupal.org/project/soda_scs_manager/issues/3642751).
- Drive SSO works again in a session that is older than the Keycloak access
  token: the Manager renews the token with the session's refresh token before
  it asks Nextcloud. When that is no longer possible, the user is asked to
  log in again (the Drive status shows a "Log in again" link) instead of
  seeing the generic SSO error, and Keycloak is asked again only after five
  minutes.
  Related: [#3642752](https://www.drupal.org/project/soda_scs_manager/issues/3642752).
- A project created while Nextcloud was unavailable gets its Team Folder
  (and Nextcloud group, with owner and members in it) as soon as a WissKI,
  JupyterHub or the project mount needs it, instead of failing with "not
  ready yet" every time. The warning
  on creation says so, and project names lose leading and trailing spaces on
  creation and rename. **Find older projects without a Team Folder with
  `drush soda_scs_manager:backfill-project-team-folders --all --dry-run`.**
  Related: [#3642753](https://www.drupal.org/project/soda_scs_manager/issues/3642753).
- Renaming a project renames its Keycloak group label and its Team Folder
  again; the edit form never noticed the rename before. The project's WissKI
  instances are redeployed with the new folder path, so they keep their
  Drive files; a WissKI that cannot be redeployed is named in an error
  message and keeps its old deployment.
  Related: [#3642753](https://www.drupal.org/project/soda_scs_manager/issues/3642753).
- A failed request to Portainer, Nextcloud, Keycloak, WebProtégé, the
  triplestore or the Docker API is logged as one line with method, address
  and status, plus a shortened response, instead of the whole request and
  response at debug level.

## [4.9.0] - 2026-11-27

### Added

- `drush soda_scs_manager:delete-orphaned-nextcloud-groups` lists the
  Nextcloud groups of projects and applications that no longer exist; with
  `--apply` it deletes the empty ones. Groups that still have members are
  kept. **After the update, run it once without `--apply`, check the list,
  then run it with `--apply`.**
  Related: [#3642180](https://www.drupal.org/project/soda_scs_manager/issues/3642180).

### Fixed

- Deleting a project, a WissKI, SQL or triplestore application, or an
  account no longer leaves empty groups in Nextcloud. The project group and
  the application's `-admin` and `-user` groups are now deleted in Nextcloud
  together with the Keycloak group.
  Related: [#3642180](https://www.drupal.org/project/soda_scs_manager/issues/3642180).
- Deleting an account no longer logs an error when the user never opened
  WebProtégé. The missing WebProtégé account is logged as a notice.
  Related: [#3642180](https://www.drupal.org/project/soda_scs_manager/issues/3642180).
- While a demo project is being set up or reset, its project page no longer
  links into the project: the application cards cannot be opened yet and the
  Files section shows a note instead of the "Go to file system" button. Users
  who followed the tutorial landed on "folder not found" in Nextcloud or on a
  half-installed application. The links appear when the demo is ready (the
  page reloads by itself). **Update `scs_custom_theme` together with the
  module: it styles the new notes.**
  Related: [#3642169](https://www.drupal.org/project/soda_scs_manager/issues/3642169),
  [#143](https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/issues/143).
- The module now declares the core modules Node and Block as dependencies.
  It ships the Documentation content type and places blocks when it is
  installed, so installing it on a site without them failed. Existing sites
  already have both enabled; nothing to do.
  Related: [#3642221](https://www.drupal.org/project/soda_scs_manager/issues/3642221).

## [4.8.3] - 2026-11-27

### Fixed

- The detail page of a triplestore application shows the "Endpoint access"
  card again: public read (as a checkbox), SPARQL read and write endpoints,
  user, password and token. The redesigned detail template never printed it.
  The detail page of a SQL database application now has a "Database access"
  card with the database user and password. Password and token stay hidden
  until clicked. The SQL and triplestore cards on the stack detail page link
  to these pages again with a "Details" button. The cards are shown only to
  the owner of the application and to administrators.
  Related: [#3642133](https://www.drupal.org/project/soda_scs_manager/issues/3642133).
- The create-project wizard is easier to use with the keyboard and screen
  readers: focus moves into the dialog when it opens and to the first field of
  each step, Tab and Shift+Tab stay inside the dialog, and Enter in a
  single-line field goes to the next step.

## [4.8.2] - 2026-11-25

### Fixed

- SCS Manager admins see the "Delete" button on every project page and the
  "Reset demo" link on every demo project, not only on their own. Access to
  the routes was already granted; only the buttons were hidden. On the
  dashboard, the "Delete" entry of a project card's menu is now shown only to
  the owner and SCS Manager admins; other members got an access-denied page
  when they used it.
  Related: [#3641351](https://www.drupal.org/project/soda_scs_manager/issues/3641351).

## [4.8.1] - 2026-11-23

### Fixed

- Show the sliders icon on the SCS Manager administration menu link
  (`soda_scs_manager.administration`), not only on `system.admin`.

## [4.8.0] - 2026-11-23

### Added

- Demo versions can be moved between sites:
  `drush soda_scs_manager:demo-export <version>` writes
  `demo-v<version>.tar.gz` and a `.sha256` file,
  `drush soda_scs_manager:demo-import <archive> [--activate]` checks and
  imports it as a ready version marked "imported", and
  `drush soda_scs_manager:demo-versions` lists the versions. Builds now also
  write `manifest.json` into the version directory. Update 11044 adds the
  origin field to demo versions. Related: [#3640915](https://www.drupal.org/project/soda_scs_manager/issues/3640915).
- Projects can be handed to another account with
  `drush soda_scs_manager:project-transfer <project> <account>`. The new owner
  gets the database, triplestore, WebProtégé and Team Folder access first;
  each WissKI of the project is then redeployed once with the accounts of the
  new owner. The previous owner stays a member with the admin role on the
  WissKIs (`--remove-previous-owner` drops that). A failed WissKI step puts
  the WissKI back as it was.
- Service account `scs_demo` (update 11043), protected from deletion like
  uid 1: the profile delete form, the admin cancel forms, the bulk cancel
  action and `drush user:cancel` refuse it.
  **Set `SCS_DEMO_ACCOUNT_PASSWORD` in the deployment `.env`, recreate the
  manager container and run `drush soda_scs_manager:demo-account`**; it
  creates the matching Keycloak and Nextcloud accounts. New installations run
  the same command once after setup.

### Changed

- Demo create and reset rewrite the base URIs of the copied WissKI to the
  demo WissKI: entity URIs, graphs and page links in the triplestore, the
  WissKI URI tables and the config (e.g. IIIF server), from the source's
  default graph and domain to the demo's. URIs that other WissKIs minted
  stay. Versions built before read the bases from the source WissKI while it
  exists. Related: [#3640914](https://www.drupal.org/project/soda_scs_manager/issues/3640914).
- "Use as demo project" hands the source project and its applications to
  `scs_demo` in the background, so deleting the account of the admin who set
  it up no longer deletes the demo source. The source WissKI restarts once.
  **Choose the demo project again after the update** to move an existing
  source to `scs_demo`. Until the handover has worked, the demo page says so
  and the owner of the source cannot be deleted. Related: [#3640913](https://www.drupal.org/project/soda_scs_manager/issues/3640913).
- The module needs Drupal 11.2 or later (`core_version_requirement: ^11.2`).
- The user names `scs_demo` and `scs-demo` are reserved at registration.

## [4.7.2] - 2026-11-23

### Fixed

- Demo WissKIs no longer show a second SSO button on the login page: the
  restore deletes the OpenID Connect clients that the template database
  brought from its source instance. The login and logout redirects of the
  template (e.g. `/wisski_home`) are kept instead of being emptied.
  **Existing demos keep the stale client until they are reset, or until it is
  deleted at `/admin/config/people/openid-connect` of the demo WissKI.**

## [4.7.1] - 2026-11-19

### Changed

- Unit tests cover demo template build guards (refuse unfinished source WissKIs,
  restart Varnish after restore or import) and writing the owner token into the
  Salz adapter after OpenGDB recreate.

## [4.7.0] - 2026-11-18

### Added

- Administration has an "Orphan resources" page that lists Portainer stacks,
  MariaDB databases and triplestore repositories that still exist in the
  backend but have no matching SCS Manager stack or component entity, and
  stacks or components that still point at a deleted project. Each category
  explains when something counts as an orphan (hover title and description).
  Selected items can be deleted after a confirmation; deletion runs as a
  Drupal batch with a progress page (one item per request). Shared
  infrastructure databases are ignored.

### Changed

- Application role controls now expand beneath each member's email in the
  team editor, with changes applied using Save. **Update the SCS custom theme**
  for the outlined member rows and the edit button's expanded state.
- The Varnish cache, snapshot and WissKI update confirmations open in overlays
  on the application details page.
- The WissKI update confirmation uses primary Update and secondary Cancel
  buttons side by side. **Update the SCS custom theme** for the action layout.
- The demo reset confirmation now opens in an overlay on the project page.
- The SCS Administration overview uses Drupal's standard admin menu block
  page, so Gin and Claro can render it. The custom card grid is gone.

### Fixed

- Demo templates: building a version refuses a source WissKI that has not
  finished its installation, before anything is stopped. Before, the build
  stopped the WissKI during its installation; it did not start again, and the
  version was still marked ready. A demo WissKI keeps its own install state
  when the template is restored into it. Provisioning fails when the WissKI of
  the template lacks one of the roles of the `api-import` account, instead of
  creating the account without them, and an existing `api-import` account gets
  the roles too. The Team Folder copy skips `.ipynb_checkpoints`, and the
  Jupyter home in a template no longer contains the runtime files, history,
  workspaces and caches of the source user. Varnish is restarted after the
  WissKI container starts again (demo build and restore, snapshot create and
  restore). When the manager issues a new triplestore token for a user (their
  OpenGDB account was created again), the adapters of the user's running
  WissKI instances get the new token; a demo restore also writes the current
  token. Before, such a WissKI kept the old token, so every read and write of
  its triplestore was refused and the notebook import stored nothing.
  **Build a new demo template version from an installed source
  WissKI that has the `api-import` account and the role `wisski_api_import`,
  then activate it, and reset existing demo projects.**
  Related: [#3639291](https://www.drupal.org/project/soda_scs_manager/issues/3639291).
- Demo jobs: a job that finishes within a second (for example a template
  build that is refused at once) no longer shows "Could not start the demo
  jobs". The start counts as done when the queue run is still going or has
  already taken the jobs.
  Related: [#3639298](https://www.drupal.org/project/soda_scs_manager/issues/3639298).
- A dashboard, project, application, conversation or demo project page left
  open after the session expired no longer polls the health status, the
  notification count, the messages or the demo status forever. The first
  refused request stops the polling and the status tooltip asks to reload the
  page. Background requests of an expired session get a
  plain 403 instead of a redirect to Keycloak, so the log is no longer flooded
  with "access denied" and "Send authorize request" entries.
  Related: [#3639179](https://www.drupal.org/project/soda_scs_manager/issues/3639179).
- The application forms reject a name that an existing application already
  uses, also when the existing one stores it with a prefix (a WissKI's
  database, triplestore and stack, or a standalone SQL database or
  triplestore). Before, a taken WissKI name passed the form and failed only
  while the WissKI was created ("A database with this application name already
  exists"). A rejected name is logged with the names it collides with.
  Related: [#3639084](https://www.drupal.org/project/soda_scs_manager/issues/3639084).
- The "Add application" dialog shows the reason the server gave when an
  application cannot be created, for example that the name is taken. Before,
  it only showed the general list of possible reasons. The Create-Project
  wizard now also shows a single error message, not only lists of several.
  Related: [#3639084](https://www.drupal.org/project/soda_scs_manager/issues/3639084).
- The Create-Project wizard checks each application on the server when you
  leave its step, before the project is created. A taken name or another
  invalid value is shown in that step, and you can correct it there. Before,
  the wizard created the project first, and an invalid application stopped it
  and every application after it.
  Related: [#3639087](https://www.drupal.org/project/soda_scs_manager/issues/3639087).
## [4.6.0] - 2026-11-17

### Added

- WebProtégé applications have an "Import ontology" tab. The owner uploads an
  RDF/XML, Turtle or OWL functional syntax file, and its axioms are added to
  the project's ontology; nothing is removed. The file's `owl:imports` are
  loaded too, but only from public http(s) addresses: imports of internal
  addresses, local files or relative paths are refused. OWL/XML files get a
  hint to save them as RDF/XML; files are limited to 50 MB. WebProtégé's own
  "Apply external edits" cannot do this for projects created by the SCS
  Manager: it only merges an ontology with the same ontology IRI, imports
  nothing and still reports success.
  Related: [#3638992](https://www.drupal.org/project/soda_scs_manager/issues/3638992).

### Fixed

- A WebProtégé project created by the SCS Manager gets a first revision right
  away. Before, it stayed empty until someone edited it: its ontology could
  not be downloaded, and building a demo template from the project failed at
  "Export WebProtégé ontology".
  Existing projects are repaired before their ontology is downloaded.
  **After updating, run `drush soda_scs_manager:backfill-webprotege-projects --all`
  once to repair all existing WebProtégé projects.**
  Related: [#3638989](https://www.drupal.org/project/soda_scs_manager/issues/3638989).

## [4.5.0] - 2026-11-17

### Added

- The detail page of a stack or a component (WissKI, database, triplestore,
  …) has a **Snapshots** card: the newest snapshots of the application with
  their date, and a **Create snapshot** button for the owner and
  administrators. The card is hidden when the viewer can neither create nor
  see a snapshot (e.g. WebProtégé, JupyterHub).
  Related: [#3638861](https://www.drupal.org/project/soda_scs_manager/issues/3638861).
- Administrators can write to users. Under **Conversations** in the
  administration and in **Configuration → SODa SCS Manager** they send a
  message to users (including **All** as one recipient chip) or to the members
  of one or more projects; each user gets a conversation of their own and can
  reply. Conversations show as chat bubbles, refresh while open, and count
  towards the message badge, for the user and for all administrators. Authors
  edit and delete their own messages, administrators delete any message or a
  whole conversation; a deleted message stays as "Message deleted". The admin
  list filters and sorts by user, subject, activity and status. Message text
  supports simple Markdown (headings, bold, italic, underline, strike, links).
  Deleting an
  account deletes its conversations. **Run drush updb** (update 11042 installs
  the conversation tables).
  Related: [#3638680](https://www.drupal.org/project/soda_scs_manager/issues/3638680).
- The demo panel on the project page shows what the demo job is doing: queued
  since when, the current step, waiting for the WissKI installation with the
  time of the next attempt, or the reason it failed (the step, or that the
  WissKI did not finish within an hour). The demo badge on the dashboard
  shows the same line as a tooltip, in the viewer's language.
  Related: [#3638495](https://www.drupal.org/project/soda_scs_manager/issues/3638495).

### Changed

- Conversation and message UI styling: the module keeps layout classes only;
  colours and radii for bubbles, chips and unread marks live in
  `scs_custom_theme` (`_messages.scss`).
- **Breaking:** the module no longer ships any CSS: it only sets CSS classes,
  and all front-end styling lives in `scs_custom_theme` (`assets/scss/manager/`).
  Tailwind utility classes and inline styles in the markup were replaced by
  semantic classes; the registration honeypot is hidden with core's
  `visually-hidden` class. The `globalStyling` library, `pcss/`, `css/` and
  the Node/Tailwind build are gone; sites or themes that attached
  `soda_scs_manager/globalStyling` must drop that dependency. Module admin pages under Gin show Gin's
  defaults. The unused start page, catalogue and sidebar navigation block
  are left unstyled.
  **Update `scs_custom_theme` together with the module; without it the
  front pages lose their styling.**
  Related: [#3638885](https://www.drupal.org/project/soda_scs_manager/issues/3638885).
- A service key can only be opened, changed or deleted by its owner and by
  roles with **Administer SODa SCS Manager**.
- Roles with **Administer SODa SCS Manager** now have full access to all
  projects, components (databases, triplestores, WissKI components) and
  service keys, as they already had to stacks. Before, these entity types
  checked permissions that were not defined, so only roles with "Is admin"
  passed. **Check which roles have Administer SODa SCS Manager**: they can
  now open, change and delete other users' projects and service keys.
  Related: [#3638865](https://www.drupal.org/project/soda_scs_manager/issues/3638865).
- **Configuration → SODa SCS Manager** (`/admin/config/soda-scs-manager`) is
  now an overview of the settings, the demo project, the Keycloak
  registrations and the conversations. The Keycloak registrations moved there
  from **People**; the old address `/admin/people/keycloak-registrations`
  forwards to the new one, so links in earlier approval e-mails still work.
  Related: [#3638680](https://www.drupal.org/project/soda_scs_manager/issues/3638680).
- Deleting a project now deletes its WissKI instances, databases and
  triplestores too, with their data; before, only demo projects took their
  WissKI along, and the others stayed without a project. A WissKI, database
  or triplestore of another member stays and only loses the link to the
  deleted project. The delete dialog says so. When one cannot be deleted,
  the project and its members stay. Deleting an account applies the same rule to the projects it owns:
  before, it deleted the applications of other members in them as well.
  Related: [#3638570](https://www.drupal.org/project/soda_scs_manager/issues/3638570).
- Deleting a project shows a progress bar and deletes its applications one
  per request. Before, a project with several WissKI instances could run into
  the time limit of the request and end with an error page, half deleted.
  When an application cannot be deleted, the project page opens with the
  reason, and the project stays. While a project is being deleted, a second
  delete of it is refused.
  Related: [#3638705](https://www.drupal.org/project/soda_scs_manager/issues/3638705).
- A new WebProtégé application keeps the label you enter. The create form no
  longer adds " (WebProtégé)" to it; its card is already titled "WebProtégé".
  Update 11041 removes the suffix from existing WebProtégé labels.
  **Run `drush updb`.**

### Fixed

- The messages of the first and last name check (registration, profile) are
  translated into German.
- A first or last name with digits is now refused with "… may not contain
  digits." instead of the general message about allowed characters, which
  did not say what was wrong.
  Related: [#3638863](https://www.drupal.org/project/soda_scs_manager/issues/3638863).
- Log messages no longer lose text after a `-p` inside other words: container
  names such as `wisski-prod--drupal`, `--port` and `--password` stay
  readable. Passwords in quotes with spaces and SQL passwords after
  `IDENTIFIED BY` are now redacted completely.
  Related: [#3638862](https://www.drupal.org/project/soda_scs_manager/issues/3638862).
- Deleting an account (profile delete, the account cancel forms, the link in
  the confirmation e-mail, `drush user:cancel`) removes the WissKI instances,
  databases and triplestores of the projects it owns first, one per request
  with a progress bar, and deletes the account afterwards. While a project of
  the account is being set up or deleted, the account delete is refused.
  Before, all of it ran in one request, and an account with several WissKI
  instances could run into the time limit and stay half deleted.
  Related: [#3638781](https://www.drupal.org/project/soda_scs_manager/issues/3638781).
- The Nextcloud mount check that runs every minute asks Keycloak only for
  users with a stored Nextcloud app password, not for every active user. A
  user whose Keycloak account is gone is skipped for a day, or until they
  log in or connect Nextcloud again, so the Keycloak error "User not found"
  is logged once a day instead of every minute.
  Related: [#3638812](https://www.drupal.org/project/soda_scs_manager/issues/3638812).
- A triplestore created after the user's triplestore account was deleted
  (for example by an administrator) gets a working token again. The account
  was created again, but the "Triplestore token" key kept the token of the
  deleted account, which the triplestore rejected.
  Related: [#3638810](https://www.drupal.org/project/soda_scs_manager/issues/3638810).
- When the user's triplestore account has to be created again, it gets its
  rights on the user's other triplestores back, not only on the new one.
  Before, those triplestores still existed but could no longer be queried
  with the user's token.
  Related: [#3638851](https://www.drupal.org/project/soda_scs_manager/issues/3638851).
- A WissKI that cannot be created no longer leaves its database, triplestore
  and stack behind; a database or triplestore that fails on its own removes
  what it created too. Before, they stayed without a working WissKI, and the
  next WissKI with the same name got a "-2" machine name. Deleting a
  database, triplestore or WissKI instance now stops when its database,
  repository or Portainer stack cannot be deleted, instead of dropping the
  record and leaving the data. Existing leftovers have to be deleted by hand.
  Related: [#3638552](https://www.drupal.org/project/soda_scs_manager/issues/3638552).
- A WissKI that cannot be created no longer leaves its Keycloak client and
  groups behind, and deleting a WissKI stack without a WissKI instance deletes
  them too, unless they belong to another WissKI. Before, the next WissKI with
  the same name failed with "Client … already exists".
  Related: [#3638568](https://www.drupal.org/project/soda_scs_manager/issues/3638568).
- A demo project can no longer be deleted while its demo job is creating or
  resetting the apps; the delete says so and works once that step is done.
  Before, a WissKI that the job created during the delete stayed without a
  project. A job that starts during the delete stops without creating
  anything.
  Related: [#3638567](https://www.drupal.org/project/soda_scs_manager/issues/3638567).
- An account can no longer be deleted (own profile or by an admin) while the
  demo job of its demo project is creating or resetting the apps; the form
  says so and works once that step is done. Before, a WissKI that the job
  created during the delete stayed without a project.
  Related: [#3638643](https://www.drupal.org/project/soda_scs_manager/issues/3638643).
- Demo jobs started by drush as root (by hand or from a host timer) run
  again. The run writes its output to `/tmp/scs-demo-queue-root.log`, because
  root may not open the web server's `/tmp/scs-demo-queue.log`; before, the
  run did not start and the jobs stayed queued.
  Related: [#3638553](https://www.drupal.org/project/soda_scs_manager/issues/3638553).
- Deleting a demo project now also deletes the WissKI of the demo with its
  database and triplestore. Before, they kept running, and the user's next
  demo got a WissKI with a "-2" machine name. A WissKI that a member, or the
  owner from another project, added to the demo project stays. If the demo
  WissKI cannot be deleted, the project and its members stay as they were.
  Related: [#3638514](https://www.drupal.org/project/soda_scs_manager/issues/3638514).
- Deleting a WissKI stack keeps the stack when its database, triplestore or
  WissKI instance cannot be deleted, and says which part failed. Before, the
  stack was deleted anyway and the part that failed was left behind without
  it.
  Related: [#3638514](https://www.drupal.org/project/soda_scs_manager/issues/3638514).
- Resetting a demo whose WissKI was left incomplete by a failed setup now
  fails at once and says to delete the WissKI in the project first, instead
  of waiting an hour for an installation that never runs.
  Related: [#3638496](https://www.drupal.org/project/soda_scs_manager/issues/3638496).
- A demo job that waits for the WissKI installation no longer writes the same
  steps again on every attempt. A demo whose template version was deleted
  during a reset is now marked as failed instead of showing as busy forever.
  Related: [#3638495](https://www.drupal.org/project/soda_scs_manager/issues/3638495).
- A demo project is created even when the source WissKI of the active demo
  template has no `api-import` account. The account is then created in the
  demo WissKI with the roles `wisski_user` and `wisski_api_import`, and a
  warning in the log names the demo template and the demo project. **Add the
  account to the source WissKI and build a new template version.**
  Related: [#3638487](https://www.drupal.org/project/soda_scs_manager/issues/3638487).
- The demo project of a new user gets its WissKI again. The demo was started
  before the sign-in had stored the user's Nextcloud credentials, so the
  background job stopped with "Nextcloud account … is not connected". The
  credentials are now stored at sign-in, before the demo is queued, and only
  when a demo will be queued. Demos are created only for sign-ins through
  OpenID Connect (Keycloak).
  Related: [#3638489](https://www.drupal.org/project/soda_scs_manager/issues/3638489).
- Deleting a triplestore removes its read and write rights from the owner's
  OpenGDB account and keeps the rights to the owner's other triplestores.
  Before, the remaining rights were sent to OpenGDB in a form it does not
  expect, and a failed update went unnoticed. When the rights cannot be
  removed, or the account cannot be read, the triplestore is not deleted and
  the log names the triplestore and the HTTP status. A missing OpenGDB
  account (e.g. after the owner was renamed or deleted) no longer blocks the
  delete. The OpenGDB account itself stays until the user account is deleted.
  Related: [#3638647](https://www.drupal.org/project/soda_scs_manager/issues/3638647).
- A new user gets a WissKI again on hosts where the Nextcloud mounts root
  belongs to root (as `setup-nextcloud-mounts.sh` leaves it). The Manager
  could not create the user's mount directory there, so every WissKI of a
  user without that directory, including the demo, failed with "Could not
  create mount directory". The Nextcloud mounter now creates the directory
  when the Manager cannot.
  Related: [#3638703](https://www.drupal.org/project/soda_scs_manager/issues/3638703).

## [4.4.0] - 2026-11-12

### Added

- The WissKI create form has a checkbox "With WissKI Default Data Model",
  checked by default. Without it, the WissKI starts as a plain Drupal/WissKI
  site with the triplestore adapter but without the WissKI ontology and the
  default data model. Needs a WissKI base image that accepts an empty
  `WISSKI_DEFAULT_DATA_MODEL_VERSION`. **Run `drush updb` (update 11040).**
  Related: [#3637662](https://www.drupal.org/project/soda_scs_manager/issues/3637662).

### Fixed

- URLs of deleted or unknown components, stacks, projects and other SCS
  entities show the "Page not found" page (404) instead of "Something went
  wrong" (500).
  Related: [#3637698](https://www.drupal.org/project/soda_scs_manager/issues/3637698).
- Pages of the SCS Manager no longer show the PHP 8.4+ deprecation
  "Implicitly marking parameter $machineName as nullable" from
  `SodaScsOpenGdbHelpers::createUser()`; the parameter is now explicitly
  nullable.
  Related: [#3637657](https://www.drupal.org/project/soda_scs_manager/issues/3637657).
- Creating an application that fails now shows one message that names the
  failed step and, where it is safe, the reason (database name taken,
  Nextcloud account not connected, Team Folder not ready) instead of
  "Cannot create stack … See logs". The log entry keeps the original
  exception and its backtrace instead of "Unknown error occurred". A failed
  triplestore repository request now stops the creation instead of saving a
  triplestore without repository.
  Related: [#3637658](https://www.drupal.org/project/soda_scs_manager/issues/3637658).
- Creating a WissKI no longer fails when its Drupal container starts a few
  seconds after the stack: the SCS Manager waits up to 30 seconds for it and
  otherwise looks the container up later. The container is matched by its
  exact name, so a WissKI can no longer store the container of another
  WissKI whose name contains its own.
  Related: [#3637658](https://www.drupal.org/project/soda_scs_manager/issues/3637658).

### Security

- The "Something went wrong" error page no longer prints the exception
  message, which anyone, including anonymous visitors, could see (e.g. SQL
  errors or service host names). The message stays in the log.
  Related: [#3637698](https://www.drupal.org/project/soda_scs_manager/issues/3637698).

## [4.3.3] - 2026-11-11

### Fixed

- Create-application forms derive an empty `machineName` from the label while
  the POST is read (`#value_callback`), before Form API `#required` runs. The
  field stays required. The 4.3.2 derive in `validateForm()` was too late:
  `FormValidator` had already rejected the empty widget, so the Create Project
  wizard still failed under JS aggregation. The wizard also fills the field
  before submit.
  Related: [#3637344](https://www.drupal.org/project/soda_scs_manager/issues/3637344).

## [4.3.2] - 2026-11-11

### Fixed

- The Create Project wizard creates selected applications even when JS
  aggregation is on (as on production). The stack and component create forms
  derive `machineName` from the label on the server if the client left it
  empty, and validation messages name the field again
  (`#title_display` invisible instead of an empty title).
  Related: [#3637344](https://www.drupal.org/project/soda_scs_manager/issues/3637344).

## [4.3.1] - 2026-11-10

### Fixed

- The German translation file is valid gettext again (`msgfmt -c` reported
  34 errors). Three strings of the Keycloak registration form lacked their
  closing quote, so their German text never reached the form; 31 duplicate
  entries are merged, keeping the translation the import used so far.
- Gin's status field template no longer triggers a PHP 8.5 deprecation on
  non-node Views (for example People). When the row has no
  `node_field_data_langcode`, preprocess fills it from the row entity's
  language so `hasTranslation()` gets a string instead of `NULL`.

## [4.3.0] - 2026-11-10

### Changed

- The module ships its own UI styles: `css/soda-scs-manager.css`, built from
  `pcss/` with `npm run build`. The `globalStyling` library no longer depends
  on `soda_scs_manager_theme`, and installing the module no longer needs or
  installs that theme.

### Removed

- The dependency on `soda_scs_manager_theme`. Update 11039 uninstalls the
  theme (with its blocks and settings) unless it is the default or admin
  theme; on sites where its files are already gone it is removed from the
  installed themes. **Remove `web/themes/custom/soda_scs_manager_theme`**
  after the update.
- The site-wide styles that came with the theme bundle: Tailwind's preflight
  reset, the `html`/`body` font (Inter), Olivero/Claro page-frame and
  cookie-banner rules. In the SCS deployment `scs_custom_theme` provides them
  now; **another front theme must bring its own base reset and fonts**.

## [4.2.0] - 2026-11-10

The tag `4.1.1` on git.drupal.org was never released; its changes are part of this release.

### Added

- SCS system check, in the Drupal status report (`/admin/reports/status`)
  and as `drush scs:check` (`--problems` lists only warnings and errors;
  exits with 1 on errors). It checks the required SCS Manager settings,
  reaches MariaDB (root), Portainer (with its token), Keycloak, Nextcloud,
  the Nextcloud mount sidecar, the triplestore, JupyterHub and WebProtégé,
  checks the snapshot directory and its free space, the host timers, the
  demo and WissKI update queues and whether every WissKI container runs.
  The status report reuses a run for five minutes.
- `drush scs:heartbeat <name>`: the systemd timer units call it after each
  run, so the system check can tell a missing or stopped host timer.
  **Re-copy the unit files** from `01_scripts/global/` to
  `/etc/systemd/system/` and run `systemctl daemon-reload`.

- The version card of a WissKI instance names the running build as
  "<commit> from <date>", and for development instances the commit and build
  date of the next image (read from the image registry). The update button
  names its target ("Update to 5.6.1").

### Changed

- WissKI updates run as queued background jobs instead of inside the web
  request, which php-fpm ends after 600 seconds, possibly in the middle of a
  rollback. The update button, "Set package environment" and the automated
  updates form queue the update (queue `soda_scs_manager_wisski_update`) and
  start `drush queue:run` in the background; updates run one after the
  other, and a lock keeps a second update of the same instance from
  starting. The version card shows "Update running" with the current step
  while it runs, reloads when it ends, and shows the outcome for a day. The
  Update button is hidden while an update is queued or running.
  The host timer `scs-wisski-update-queue.timer` (deployment repo,
  `01_scripts/global/`) picks up updates whose background run did not start.

### Fixed

- The onboarding tour now outlines all relevant clickable file, application,
  and subsystem controls using the colours shown in the instructions.
- WissKI updates no longer destroy data when the database update fails. The
  rollback could cut a site's database in half: it ran inside the old Drupal
  container while Portainer was still replacing it, so the restore was
  killed mid-import (seen on a development instance, whose `config` table
  lost every row after `views.view.*`).
  - After the redeploy, the update waits until Portainer has actually
    replaced the Drupal container (up to three minutes) before it checks
    health and runs `drush updatedb`.
  - The pre-update dump is written from the MariaDB container to
    `<snapshot root>/.wisski-update-backups/<instance>/<timestamp>.sql`
    instead of `/opt/drupal/bkp` inside the WissKI container, which did not
    survive the redeploy. The dump is checked for completeness; the three
    newest updates keep their dumps.
  - `drush updatedb` is retried twice before the update counts as failed, so
    a dropped Redis connection right after the redeploy no longer triggers a
    rollback.
  - The rollback stops the WissKI container, dumps the current state to
    `<timestamp>-failed-update.sql`, and restores from inside the MariaDB
    container. The error names the dump files.
- A failed WissKI update now returns to the previous version, not only the
  previous database. Before the redeploy the manager records the Portainer
  env, the compose stack ref and the running Drupal image by registry digest
  (`main@sha256:…`, so this also works for development instances on a
  rolling tag), plus the entrypoint's package-set marker. Any failure from
  the redeploy on (redeploy error, Drupal not healthy, `drush updatedb`)
  restores the database, resets the marker so the old entrypoint does not
  re-import recipe config, redeploys the recorded state, and leaves
  maintenance mode once Drupal is healthy. If the previous version cannot be
  redeployed, the site stays in maintenance mode on the new image with the
  restored database.
- A failed pre-update dump no longer leaves the site in maintenance mode.
- Operations never left their first status: `updateOperation()` called
  `fields()` once per field, and each call replaced the previous list, so
  only the `updated` time was written. Completed and failed operations now
  say so.
- Progress steps stored their time as single-precision float, which rounds a
  Unix timestamp to about two minutes, so the steps of an operation came
  back in random order. Update 11038 changes `soda_scs_steps.created` to
  double.

## [4.1.0] - 2026-11-09

### Added

- WissKI application pages show an "Admin tasks" panel for SCS
  administrators. "Clear Varnish cache" lives there; its explanation is now
  a tooltip on the button.
- The version card of a WissKI instance has an "Update" button for SCS
  administrators when automated updates are on. Production instances move to
  the latest production version; development instances are redeployed with
  the current development images.
- Production instances show which newer version is available. Development
  instances show the commit of the running image (OCI label
  `org.opencontainers.image.revision`; locally built images have none).

### Changed

- Updating a development instance to "Nightly" keeps its version label
  (for example `5.x`) instead of `nightly-<timestamp>`.

### Removed

- Removed the "WissKI 8.x-4.x Development" option when creating a WissKI.
  Development instances run WissKI 8.x-4.x themselves; update 11037 drops the
  `wisski8x4xDevelopment` field and `WISSKI_8X_4X_DEVELOPMENT` is no longer
  passed to the container.

## [4.0.0] - 2026-11-06

### Added

- Guided onboarding tour across the dashboard, a project and an application
  page, with the overlay centered or placed next to the highlighted elements.
  It starts on a user's first visit and takes them to the dashboard, can be skipped or closed with
  Escape, and can be restarted via "Start onboarding tour" in the
  account menu (temporary development trigger). German translations included.
- Project owners and SCS administrators can set each team member's role per
  WissKI instance (Administrator or User) from a role button in "Edit team
  members". The change goes straight to the instance's Keycloak `-admin` /
  `-user` groups and applies at the member's next login; the owner is always
  administrator.

### Changed

- The login route now redirects directly to the configured Keycloak provider
  instead of displaying an intermediate Drupal login page.
- The registration page is restyled to match the site design: heading, card
  layout, first and last name side by side, and legal checkboxes with their
  text beside the box.

### Removed

- Removed the separate co-working first-login intro; the guided onboarding tour
  now starts instead.

### Security

- Keycloak component groups are matched by exact name, so a member is never
  synced into a similarly named group of another instance.
- Project pages are visible only to the owner, listed members and SCS
  administrators. Any other signed-in user who opens a project URL is denied.

### Changed

- Approved platform users get one demo project automatically on sign-in. The
  project card is there for onboarding; WissKI, JupyterHub and WebProtégé
  fill in the background. Creating an own project stays optional. The
  create-project wizard no longer offers New and Demo tabs.
- While a demo is being set up, the project page lists each application that
  is not ready yet in the sidebar. A line disappears as soon as that
  application is ready: Jupyter once its stack exists, even while the server
  is stopped, WebProtégé once its component exists except while the ontology
  import is the current step, and WissKI once it is running again after the
  restore. Each line shows a spinning throbber next to its status. The
  application cards are rebuilt when an application is created and again when
  that application is ready.
- Demo projects include WissKI, JupyterHub and WebProtégé with sample data.
  Standalone SQL databases and triplestores are no longer created or
  restored. The WissKI stack still has its own database and triplestore.
- Jupyter and WebProtégé cards show the instance name, the same way as WissKI
  and the database. New Jupyter demos are named "<username> Demo-JupyterHub".

### Fixed

- A demo import no longer puts the WissKI login and logout redirects back to
  "home". Those paths stay as they are in the imported template
  ("/wisski_home"). The instance's own SSO client is still written back.
- While a demo is being set up or reset, a WissKI that is stopped only for
  the data restore stays on Starting. It no longer flips to Stopped until
  the setup job has finished.

### Added

- SCS administrators can clear the Varnish cache of a WissKI instance from
  the instance page and from the component and stack lists. The button asks
  for confirmation, then bans every cached page in that instance's Varnish
  container. The WissKI itself stays online.
- Demo projects: each approved user gets "<username> Demo", a copy of the
  central "Demo Projekt" with its WissKI, shared JupyterLab home, Team Folder
  files and WebProtégé ontology. Apps are named "<username> Demo-WissKI",
  "<username> Demo-JupyterHub" and "<username> Demo-WebProtégé".
- Owners can reset their demo project to the active demo version on the
  project page; the project card and page show the demo state while it is
  set up or reset.
- Admin page `/admin/config/soda-scs-manager/demo-project` (SODa SCS-Manager
  settings): choose the source project (renamed to "Demo Projekt"), build
  demo versions numbered `major.minor.patch` with a required changelog,
  activate or delete them. The page suggests the next patch, minor and major
  version; a new version must be higher than all existing ones. Versions are
  stored under `<snapshot root>/_demo-templates/v<major.minor.patch>/` with a
  checksummed manifest. The WebProtégé ontology is exported as a zip and
  imported into a fresh ontology project; a reset replaces that project,
  because WebProtégé can only add axioms. Needs the SCS WebProtégé endpoint
  `GET /data/projects/{id}/ontology` (image rebuild of the WebProtégé fork).
- Before a reset to a newer demo version, owners see the changelogs of all
  versions in between.
- Demo builds, setups and resets run in the queue `soda_scs_manager_demo`.
  The admin button "Start queued jobs", and creating or resetting a demo,
  start that queue in the background. No systemd timer. Update hook 11036
  installs the template entity and the project fields `demoTemplate` and
  `demoStatus`.

### Fixed

- WissKI public hostnames no longer repeat the internal `wisski-` machine-name
  prefix. A stack stored as `wisski-robert-demo` is reached at
  `robert-demo.wisski…`. Container names, volumes and Keycloak client ids keep
  the prefix. Already deployed stacks still answer on the old host until their
  Portainer env `DRUPAL_DOMAIN` and Drupal trusted hosts are updated.
- A demo that is still waiting for the WissKI installation says so, instead of
  keeping the message "Creating missing applications".
- Deleting an account (by the user or an admin) removes the projects they own
  and the accounts in Keycloak, Nextcloud, MariaDB, the triplestore and
  WebProtégé. Projects they only belong to stay; they are removed from those.
  When an owned project still has other members, the delete form asks before
  those projects go too. Needs a rebuild of the WebProtégé image so
  `DELETE /data/users/{name}` exists.
- Demo export and SQL snapshots talk to MariaDB by its container name
  (`SCS_CONTAINER_DATABASE`). The configured `dbHost` is only the DNS alias
  and Portainer cannot exec into it.
- Stopping a container no longer sends a stop request when the container is
  not running.
- Demo provisioning copies the Team Folder after a new WissKI has finished
  installing. The background queue used to exit while that job was only
  delayed, so the project folder stayed empty. Volume archives of a template
  (Jupyter home, WissKI files) are written into the snapshot directory the
  manager actually reads.

### Security

- Each demo WissKI gets its own password for the local account `api-import`.
  It is stored only in the private notebook home (`~/.wisski-demo-api.env`),
  not in the shared Team Folder and not in the template.

### Changed

- Deleting a project that still has members is blocked until those members
  are removed. The delete dialog says so and offers “Remove members and
  delete”, which drops their access and then deletes the project.
- On a finished demo project, the version sits in the right column with the
  notes and the team. It is a plain section title, without the green status
  pill.
- While a demo project is being set up, the project page shows a shimmer and
  a short progress row (WissKI, JupyterHub, SQL database, triplestore,
  WebProtégé) instead of the template version. Application cards appear as
  soon as each application exists.
- A failed demo version can be built again with the same number. That replaces
  the failed attempt. A finished version keeps its number.
- The version field only hints at the notation `{Major}.{Minor}.{Patch}`,
  without a leading `v`.
- Application configuration dialogs now show a live application preview with
  its documentation link, product name and application type.
- Application cards now show the product name, user-defined instance name,
  and application type as separate strings without added field labels.
- Add-application popup cards now use the same product and application type
  strings as application cards.
- Add-project wizard application choices now use the same translated product
  and application type strings.

## [3.1.0] - 2026-10-22

### Added

- Every project with JupyterHub has one shared JupyterLab with real-time
  collaboration instead of one notebook per member. Its hub user
  `project-<gid>` owns the server; the hub grants members access by the role
  `scs-project-<gid>` from their Keycloak groups. The Jupyter card opens the
  hub launcher `/hub/scs/projects/<gid>`, which starts the server on demand;
  start, stop and restart on the card act on this server for all members,
  and the card health shows its state. Removing a member stops a running
  server so open sessions end at once. Removing JupyterHub or the project
  stops the server and deletes its hub user and home volume
  (`jupyterhub-user-project-<gid>`); the Team Folder files stay. Needs
  `JUPYTERHUB_SCS_MANAGER_API_TOKEN` (hub service `scs-manager`).
- `drush scs:jupyter-backfill-project-servers [--dry-run]` and
  `scs:jupyter-project-status`.
- Projects with JupyterHub get a project mount: the Nextcloud service account
  `scs-jupyter` mounts the Team Folder through the rclone sidecar at
  `<NEXTCLOUD_MOUNTS_ROOT>/_projects/<gid>/<label>`, independent of the
  members' personal Drives. Adding JupyterHub adds the group
  `scs-project-mounts` to the Team Folder and mounts it; removing JupyterHub
  or the project unmounts it and removes the group. A rename remounts under
  the new label. Drupal cron reconciles the mounts (at most once per minute;
  with `automated_cron` only every few hours, so a host timer should run
  `scs:nextcloud-project-reconcile`). Needs
  `NEXTCLOUD_PROJECT_MOUNT_USER` and `NEXTCLOUD_PROJECT_MOUNT_APP_PASSWORD`
  in the manager container; without them project mounts are skipped.
- `drush scs:nextcloud-project-status`, `scs:nextcloud-project-mount
  --project=`, `scs:nextcloud-project-unmount --project=` and
  `scs:nextcloud-project-reconcile`.
- Project names are unique across the platform. Uniqueness is checked on a
  machine name derived from the label (`machineName` on `soda_scs_project`,
  umlauts transliterated), so "Mein Projekt" and "mein-projekt" collide. The
  create and edit forms check the name while typing
  (`/soda-scs-manager/project-name/check`); `scs-share` is reserved. Update
  `soda_scs_manager_update_11033` fills the machine name for existing
  projects.
- The co-working intro asks for the first project (slide 4) and then offers a
  WissKI inside it (slide 5). Both steps can be skipped.
- `drush soda_scs_manager:applications-without-project` lists applications
  created before projects became mandatory.
- Sidebar **Messages** link shows the number of unread messages and pending
  invitations as a badge, refreshed every 30 seconds via
  `/soda-scs-manager/messages-unread-count`.
- Project page **Files** section shows recent Nextcloud Team Folder activity
  for the viewing owner/member (same `scs_manager_integration` feed as the
  Nextcloud card). Placeable block **Project files (Nextcloud activity)**
  (`soda_scs_manager_project_files`) with project context for Layout Builder
  or block layout.
- `SodaScsDockerDns` resolves shared container DNS from `SCS_CONTAINER_*` /
  `INTERNAL_TS_BASE` / `NEXTCLOUD_MOUNTER_RC_URL` (settings still override),
  so naming migration does not require PHP hardcodes.
- Creating an SCS project also creates a WebProtégé ontology project. The
  project-page WebProtégé card deep-links into it; members receive EDIT.
  Configure the API key in settings (not stored in git). Backfill existing
  projects with `drush soda_scs_manager:backfill-webprotege-projects --all`.
- Hover (or tap on a phone) the application card health icon to start, stop,
  or restart dedicated containers (WissKI, MariaDB, triplestore, Jupyter
  notebook). Shared services (Nextcloud, WebProtégé, JupyterHub) are
  unchanged.
- Project pages show the user’s central services (JupyterHub, Nextcloud,
  WebProtégé). JupyterHub and Nextcloud open the project Team Folder.
  The Nextcloud card lists recent activity in that folder (via
  `scs_manager_integration` `/folders/{id}/feed`), with icons for
  created / edited / deleted (and renamed, moved, restored).

### Changed

- The create-project wizard stores the name, applications and invitations
  until a review step. The project is created only when that review is
  confirmed, so closing the window earlier leaves nothing behind.
- On the last step of the co-working introduction, the Next button becomes
  Close.

- If creating an application in the "Add application" popup fails, the popup
  stays open and shows the error with "Try again" and "Cancel" instead of
  jumping to the form page.
- A standalone WissKI component card shows only the WissKI icon; the stack
  card keeps the WissKI, triplestore and SQL icons.
- Notification close buttons and the project card's Edit/Delete menu use the
  theme buttons.
- The user mount reconcile leaves mounts under `_projects/` alone, and the
  sidecar mount lookup matches the mount point exactly instead of by suffix.
- New users start without a project: no default project is created on
  registration any more.
- Applications (WissKI, SQL, triplestore, Jupyter, WebProtégé) always belong
  to a project. Create forms ask for one of the user's projects (or take
  `?project=`); without a project they link to project creation. Stack and
  component actions reject requests without a project.
- Project creation runs through `SodaScsProjectProvisioner` (form and intro).
  It deletes the project again when the Keycloak group fails or Nextcloud
  already has a folder with that name.
- Failed application creation (WissKI and other stacks/components) keeps the
  user on the create form with the error message instead of redirecting.
- JupyterHub and WebProtégé are project applications: a project page shows
  them only when they were added to that project, at most once per project,
  owned by the project owner. Members open the project's shared JupyterLab
  and may start/stop it from the card. Adding WebProtégé creates
  (or reuses) the project's ontology project; deleting it moves the ontology
  project to trash. The add-application popup shows these tiles as
  "Already in this project" when present.
- New users and new projects no longer get JupyterHub, WebProtégé or a
  WebProtégé ontology project automatically. `backfill-webprotege-projects`
  only handles projects with a WebProtégé component. Run
  `drush soda_scs_manager:reconcile-webprotege-projects --dry-run --all` after
  `updb` to link used ontology projects and trash unused ones.
- Profile page: the username is shown as plain text instead of a disabled
  field, the picture dialog opens from an **Upload picture** button, and the
  duplicate name heading under the picture is gone.
- After deleting a stack (including force delete), redirect back to the
  related project page instead of the dashboard.
- Application health is always one of **running**, **starting**, **stopped**,
  **problem**, or **unknown**. Container states, HTTP probes, and legacy
  labels (healthy, unavailable, …) are mapped onto that set in PHP; Twig and
  JS only render those five. **Starting** replaces **unknown** while a
  container is booting (Docker health `starting`, restarting, or HTTP
  502/503 from a running container); starting or restarting from the health
  icon shows it immediately.
- The **Add Application** popup lists JupyterHub and WebProtégé as well as
  WissKI, MariaDB, and triplestore, and loads the create form in the dialog
  instead of navigating away.
- The former **Notifications** page is a general **Messages** inbox
  (sender, subject, date). Opening a message shows its body and
  type-specific actions. Project invitations are one message type
  (accept / decline); other types (private or group) can be added later
  without changing the inbox. Existing invitations are migrated on
  `update 11029`. The old `/soda-scs-manager/notifications` URL redirects
  to `/soda-scs-manager/messages`.
- Central application cards are titled **JupyterHub**, **Nextcloud**, and
  **WebProtégé** (not the per-user instance name). WissKI, database, and
  triplestore cards keep the instance title.
- Removed the **Restart Jupyter** button from the JupyterHub card; notebook
  stop and restart are on the health icon.
- Dashboard lists only **Your projects**. JupyterHub, Nextcloud, and WebProtégé
  are opened from the project page, not from a separate **Central services**
  block.
- The main-menu **Projects** tab is removed. Projects are opened from the
  dashboard. On the project page, owners (and admins) add members with **+**
  (email or username, no autocomplete). Members can remove themselves with
  **×**; admins and owners can remove other members. Members cannot remove
  other members.
- The project team editor lists pending invitations and keeps declined ones
  visible as **Declined**. A pending invitation can be withdrawn. A declined
  one can be deleted or resent. The same person cannot be invited again while
  that invitation is still pending or declined.

### Removed

- Personal Jupyter notebooks: the restart warning after creating or joining a
  project, stopping the notebook container on user deletion, and the
  notebook container prefix setting. Update 11035 deletes Jupyter stacks
  without a project.
- User field `default_project` and the default project fallbacks
  (`soda_scs_manager_update_11034`). Former default projects stay as normal
  projects.
- Nextcloud stack entities (`soda_scs_nextcloud_stack`) and the project-page
  Nextcloud card. Project files are reached through the files block; update
  11032 deletes the entities (no remote resources belong to them).

### Fixed

- Saving a user no longer fails with a TypeError when no Keycloak token can
  be fetched (Keycloak unreachable or not configured); the Keycloak field sync
  is skipped instead.
- Pages no longer fail with "Source path … has to start with a slash" on
  Drupal 11.4 while the documentation book does not exist yet: the
  Documentation menu link keeps the leading slash of its unrouted path.
- Installing the module on a fresh site works again. The companion theme was
  listed as a module dependency, which Drupal cannot resolve, so `drush en`
  aborted; the install requirements now check that `soda_scs_manager_theme`
  is present and `hook_install()` installs it. The Documentation body field
  ships its own `field.storage.node.body` as optional config, because Drupal
  11.3+ no longer creates that storage on install; sites that already have it
  keep theirs.
- The start page (`/soda-scs-manager/start`) no longer fails with a TypeError
  for users without a first name (e.g. admin or fresh SSO accounts); it greets
  them by account name.
- Deleting an application, project, or profile shows the same progress overlay
  as creating an application, instead of only relabeling the confirm button.
- The co-working intro Skip control stays inside the panel and wraps on a narrow
  screen. Close on the last step marks the introduction complete and dismisses
  it. Next no longer stays clickable on the project and WissKI steps.
- Drive connects automatically again after Keycloak login. Creating the app
  password via `occ` used the old container name `nextcloud--nextcloud`; the
  default is now `nextcloud--nextcloud--app`, so new users no longer get the
  "Connect Drive manually" prompt.
- A new project with the same label as an existing Team Folder no longer takes
  over that folder's groups. `scs_manager_integration` answers 409, and the
  manager asks for a different name (or keeps the old name on rename).
- Creating a WissKI right after its project no longer fails with "Nextcloud
  Team Folder … is not available under the owner mount yet". Nextcloud adds
  Keycloak groups only at Drive login, so the new Team Folder was missing from
  the owner's Drive. The manager now adds the owner to the Team Folder group
  when it creates the project, adds members when they accept an invitation,
  and removes them when they leave (Nextcloud provisioning API with the
  admin credentials). Before mounting, the WissKI creation repeats the step
  for its owner and clears the rclone directory cache, so the folder shows
  up at once. `scs-backfill-project-tf --grant-nc-access` uses the same API
  instead of `occ`.
- WebProtégé card links open the project's ontology even for signed-out
  users: they go through `/webprotege/oidc/login?return_to=…`, which keeps
  the target across the Keycloak sign-in (needs the matching WebProtégé
  build).
- Project pages no longer show the viewer's personal JupyterHub, Nextcloud and
  WebProtégé on every project.
- Application cards on a stack detail page (e.g. WissKI with database and
  triplestore) stayed on **Unknown** because the health polling script was not
  loaded there; they now show the live status.
- Stack detail pages crashed with “Call to undefined method
  SodaScsStackViewBuilder::resolveDeleteDestination()”. The delete-destination
  helper that already existed on the component view builder is now also on
  the stack view builder.
- Settings form save failed with browser error “invalid form control … is not
  focusable” when `accessProxy[generalSettings][containerName]` was empty and
  required inside an inactive horizontal tab. Empty config now falls back to
  `SodaScsDockerDns::accessProxy()`, and the form uses `novalidate` so Drupal
  (not HTML5) validates required fields across tabs.
- AJAX file uploads on the user edit form (and other managed-file widgets)
  failed with HTTP 500 because `WsodCatcherSubscriber` treated Drupal’s
  intentional `FormAjaxException` as an unhandled error before
  `FormAjaxSubscriber` could build the AJAX response.
- Project Nextcloud card activity feed failed with HTTP 500 when the
  `scs_manager_integration` bind mount pointed at a deleted directory.
  Recreate `nextcloud--nextcloud` after replacing that app tree so the
  OCS `/folders` API can load.

## [3.0.0] - 2026-08-12

Development line: branch `3.x`. Major release relative to `2.4.x` (application-centric dashboard).

### Breaking

- Dashboard is **project-centric**: **Central services** (Nextcloud, Jupyter, WebProtégé) above **Your projects** as cards (apps with Online/Offline, member count). Application creation moves to the project page for owners via `(+)` (with `?project=` on create forms); the old flat “add application from dashboard” UX is no longer the primary flow.
- Applications (components and stacks) may belong to **at most one** project (enforced on save + project sync; update `11026` collapses legacy multi-links: stack project → owner default → first listed).
- Breadcrumb root for SCS users is **Dashboard** (route `soda_scs_manager.dashboard`) instead of Home/Startseite (`<front>`). Entity pages append the current title as a non-linked crumb; components/stacks include the related project when set.
- New WissKI stacks use `NEXTCLOUD_MOUNT_MODE=external` and bind only the **project Team Folder** (`NEXTCLOUD_USER_MOUNT_SOURCE=…/<owner>/<project-label>` → `private://nextcloud`); app passwords are no longer injected into new WissKI stacks. Existing stacks need a re-deploy after a final bisync push (see nextcloud_webdav_mount migration notes).

### Added

- Nextcloud sidecar mount lifecycle: `NextcloudMounterClient`, encrypted Drupal storage for app passwords, `NextcloudMountManager` reconciler (cron ~1 min), and Drush `scs:nextcloud-mount|unmount|reconcile|status`.
- Connected Accounts shows Drive mount status (`mounted` / `error:…` / `disconnected`).
- Nextcloud stack entity preview with recent file activity.
- Details link on Nextcloud dashboard cards to the stack entity page.
- Project Team Folders via Nextcloud app `scs_manager_integration` (stable `machineName` = Keycloak group id, editable label as mount point).
- Default project label **Project 1** / **Projekt 1** on first user provisioning, with Keycloak attributes `gid`, `label`, `nextcloudTeamFolder`, and `containedApps` placeholder.
- Follow-up plan: `docs/plans/project-centric-services-followup.md` (Vorhaben, WissKI/DB/Jupyter/WebProtégé).
- Technical backfill guide for existing projects/Team Folders: `docs/technical/project-team-folder-backfill.md`.
- Drush command `soda_scs_manager:backfill-project-team-folders` to bring legacy projects up to Team Folder parity (Keycloak attrs, members, Nextcloud folder; optional `--grant-nc-access`).
- Keycloak `{machineName}-admin` and `{machineName}-user` groups for SQL and Triplestore components (create, delete, project member sync), matching WissKI.
- Restored theme `package.json` with npm `overrides` for locked transitive CSS tooling dependencies.
- Configurable `snapshotHostPath` setting (and `soda_scs_manager.snapshot_host_path` in settings.php) for Portainer host bind mounts.
- Nextcloud settings field for OCC Docker container name (`occContainerName`).
- `LICENSE.txt` (GPL-2.0-or-later) and Drupal.org project page copy (`docs/drupal-org-project-page.md`).

### Changed

- Nextcloud app passwords are stored encrypted in Drupal user data; Keycloak keeps only `nextcloud_login_name` (legacy Keycloak app-password attributes are migrated and cleared on read/connect).
- Nextcloud preview loads SCS-Share activity via `scs_manager_integration` (platform share `externalProjectId=scs-platform-share`) instead of the global Activity API path filter.
- Project create/edit/delete sync Nextcloud Team Folders and Keycloak group labels (group name remains the integer id).
- Snapshot manifests and Keycloak approval emails use the current site URL instead of a hardcoded production domain.
- SQL snapshot/restore Docker exec uses the configured `dbHost` container name.
- Interface translation server pattern points at `modules/contrib/`; composer metadata aligned with module dependencies.
- Settings UI / schema examples use `example.com` placeholders.

### Removed

- Site content export zip, tmp config stubs, xdebug helper scripts, and dummy `assets/options` API drafts from the packaged tree.

### Security

- Nextcloud app passwords no longer remain as plaintext Keycloak user attributes after connect/migration.
- Pin transitive npm packages against Dependabot advisories: `nanoid` 3.3.17, `svgo` 4.0.2, `postcss` 8.5.26, `picomatch` 2.3.2 / 4.0.5.

## [2.4.2] - 2026-07-20

### Fixed

- Error when stack components are missing.
- German translation of “Application” unified.

## [2.4.1] - 2026-07-02

### Added

- Internal WissKI triplestore host for SPARQL environment injection.
- Access checks for project members on delete, edit, and snapshot actions.

### Fixed

- Snapshot PFDP bypass and normalization of private file URIs.
- German translations for coworking intro and registration.

### Changed

- Input validation hardened (“bulletproofness”).

## [2.4.0] - 2026-06-30

### Changed

- UI CSS moved from the module into `soda_scs_manager_theme`.
- Improved project list rendering and tag filtering on projects.
- Package/language updates; imprint and data-policy links; language selector removed from UI where appropriate.

### Fixed

- Nextcloud manual login fallback.
- Wizard naming and translations for wizard and notifications.

## [2.3.0] - 2026-06-17

### Added

- Bearer-token login path.
- Keycloak attribute sync; deleting a user also removes the Nextcloud account and stops/removes the Jupyter user container.
- Additional manager settings (including proxy address).

### Changed

- Snapshot volume paths adjusted to the new layout.

## [2.2.0] - 2026-05-05

### Added

- Split WissKI project owner vs member permissions; only owners get admin.
- Project members added as WissKI users when creating new WissKIs.
- Project notes field.
- Email for project invitations.
- Wizard videos and sync-related media.

### Fixed

- Orphaned projects handling.
- Typed property initialization bug in project membership form.
- Hardened name/input fields.

### Removed

- Unnecessary field on projects.

## [2.1.0] - 2026-04-29

### Added

- Onboarding wizard on dashboard and front page, with validation and animations.
- WissKI ready popup on component and stack entity views.
- Projects entry points and richer start-page content.

### Changed

- Health status display on cards (shorter, clickable “available”).
- Redirects after project edit/delete/cancel go to the projects page.
- Unified wording (e.g. OpenGDB), stack/component descriptions, and translations.
- Default project labeling (“standard project”).
- Design/assets moved toward the theme; card icons and image sizing.

### Fixed

- Page attachments and container TLS logging noise.
- Snapshot paths after access-proxy replacement; Drupal container name for snapshots.

## [2.0.0] - 2026-03-18

Development line: branch `2.x`. Major release relative to `1.3.x` (projects on stacks/components; filesystem component).

### Added

- Nextcloud connection (browser login for devices by default).
- Triplestore read access, credentials, and endpoints.
- Keycloak password/user management for databases.
- Docs/menus content, translations, descriptive throbbers.

### Changed

- **Breaking:** Project management removed from stacks and components; projects simplified and removed from those forms.
- Dashboard sorting, filters, and naming polish.
- Environment variables improved (including Nextcloud).

### Removed

- **Breaking:** `file_system_component` removed.
- Shared folder approach discontinued.
- Triplestore access restricted for normal users.

### Security

- Resolved SVGO high-severity vulnerability (GHSA-xpqw-6gx7-v673).

## [1.3.0] - 2026-02-10

### Added

- Health status for WebProtégé, Nextcloud, and Jupyter on the dashboard.
- Direct links to services; WissKI version entity update.
- Issue report form (title in email subject/body; copy to reporter).

### Changed

- Landing/navigation and dashboard health/links polish.
- Documentation book navigation highlighting.

### Fixed

- Catalogue reference on empty dashboard results; list-style CSS on menus.

## [1.2.0] - 2026-01-09

### Added

- Component/stack version entities and recipe versioning.
- Automated updates for single WissKI/Drupal instances (update routine and progress).
- Terms and conditions; reset-password flow; app counting on UI.
- Snapshot permission/folder hardening.

### Changed

- Devcontainer and Varnish/Redis host/port abstraction.
- Health checks and role handling hardened.

### Fixed

- Redirect and CSS optimization bugs.

## [1.1.0] - 2025-11-26

### Added

- In-app notifications and project member notifications.
- Stack/image and recipe version display foundations.
- Improved health status on entities and list builders.

### Changed

- Project membership listing and owner-only edit/delete permissions.
- Entity create UX and admin styling.

### Fixed

- Broken project membership display; list builder cache/spacing issues.

## [1.0.0] - 2025-09-28

### Added

- Full snapshot create and restore (SQL, WissKI, bags, related cleanup).
- Project access control handler and improved member management.
- Health status on WissKI stacks.

### Changed

- Filesystem naming/permissions for snapshot workflows.
- Default project assignment and Keycloak group sync for projects.

### Fixed

- Snapshot reference deletion and restore robustness.

## [0.4.0] - 2025-08-22

### Added

- Default project for new users; project–Keycloak group syncing.
- Snapshot prototypes (SQL/filesystem/bag) toward production readiness.
- Keycloak groups and related project membership wiring.

### Changed

- Nextcloud stack imagery; machine name removed from project entity.

## [0.3.0] - 2025-06-25

### Added

- Jupyter and Nextcloud stack integration (and OnlyOffice branding).
- Keycloak registration/user settings and project member sync to Keycloak.
- Early SQL/file snapshot work and project filters/action links.
- Health checks (initial).

### Changed

- Keycloak service implementation renewed; project connect UI improvements.

### Fixed

- Keycloak user/admin group deletion and missing-user cases.

## [0.2.0] - 2024-12-18

### Added

- Stack and component entity structure with create/delete flows.
- OpenGDB repository create/delete, tokens, and bundle field definitions.
- Service keys/permissions and triplestore field configuration.

### Changed

- Module restructure and Drupal coding standards pass.
- Better error handling when OpenGDB users are missing.

### Fixed

- Bundle field mismatches; stack save/delete edge cases; settings bugs.

## [0.1.0] - 2024-08-06

### Added

- Portainer-based component provisioning and REST helpers.
- Database credential management and dynamic configuration.
- Early SODa naming, menus, and status/config pages (from prior prototypes).

### Changed

- Move toward fully Portainer-driven lifecycle for managed services.

[Unreleased]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/4.9.1...HEAD
[4.9.1]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/4.9.0...4.9.1
[4.9.0]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/4.8.3...4.9.0
[4.8.3]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/4.8.2...4.8.3
[4.8.2]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/4.8.1...4.8.2
[4.8.1]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/4.8.0...4.8.1
[4.8.0]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/4.7.2...4.8.0
[4.7.2]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/4.7.1...4.7.2
[4.7.1]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/4.7.0...4.7.1
[4.7.0]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/4.6.0...4.7.0
[4.6.0]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/4.5.0...4.6.0
[4.5.0]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/4.4.0...4.5.0
[4.4.0]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/4.3.3...4.4.0
[4.3.3]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/4.3.2...4.3.3
[4.3.2]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/4.3.1...4.3.2
[4.3.1]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/4.3.0...4.3.1
[4.3.0]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/4.2.0...4.3.0
[4.2.0]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/4.1.0...4.2.0
[4.1.0]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/4.0.0...4.1.0
[4.0.0]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/3.1.0...4.0.0
[3.1.0]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/3.0.0...3.1.0
[3.0.0]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/2.4.2...3.0.0
[2.4.2]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/2.4.1...2.4.2
[2.4.1]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/2.4.0...2.4.1
[2.4.0]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/2.3.0...2.4.0
[2.3.0]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/2.2.0...2.3.0
[2.2.0]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/2.1.0...2.2.0
[2.1.0]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/2.0.0...2.1.0
[2.0.0]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/1.3.0...2.0.0
[1.3.0]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/1.2.0...1.3.0
[1.2.0]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/1.1.0...1.2.0
[1.1.0]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/1.0.0...1.1.0
[1.0.0]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/0.4.0...1.0.0
[0.4.0]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/0.3.0...0.4.0
[0.3.0]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/0.2.0...0.3.0
[0.2.0]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/compare/0.1.0...0.2.0
[0.1.0]: https://github.com/soda-collections-objects-data-literacy/soda_scs_manager/releases/tag/0.1.0
