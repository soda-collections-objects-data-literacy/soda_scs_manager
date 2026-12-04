# SODa SCS manager fake services

Development only. With this module enabled, the SCS Manager runs without any
of its services: projects and every application type (SQL database,
triplestore, WebProtégé, WissKI, JupyterHub) can be created, shown, checked
and deleted, and nothing outside the site is called. Frontend work uses it in
the dev-manager of the deployment.

**Never enable it on a production site.** It installs only where the
environment variable `FAKE_SODA_SCS_MANAGER_ALLOWED` is `1`; the status report
shows a warning while it is enabled.

## What it does

- **HTTP:** an `http_client_middleware` answers every request of the site
  itself, through all Guzzle clients Drupal builds. Known routes of the fake
  hosts get canned answers, everything else a 503 and a log entry
  (`No fake for GET host/path`), so a missing fake shows up as a failed
  action, never as a real call. Hosts end in `.fake.invalid`, which never
  resolves.
- **State:** objects that are created and read back (Keycloak groups, users
  and clients, Portainer stacks and containers, triplestore users and
  repositories, Team Folders, WebProtégé projects, JupyterHub users, Drive
  mounts) live in key-value storage (`fake_soda_scs_manager.*`).
- **SQL:** the SQL service runs the mysql client on the database host; a
  service provider swaps it for `FakeSqlServiceActions`.
- **Settings:** on install, every empty service setting gets a fake host,
  route or credential, and a WissKI version `fake_1_0_0` becomes the default.
  Settings a site has already set stay; requests to those hosts get the 503.
- **Accounts:** every account gets a Keycloak identity (openid_connect
  authmap) and a connected Drive account, as if it had logged in through
  Keycloak.

| Service | Host | Answers |
|---|---|---|
| Keycloak | `keycloak.fake.invalid` | token, groups, users, clients, memberships |
| Nextcloud | `nextcloud.fake.invalid` | SCS integration API (Team Folders), OCS users and groups, app passwords, activity, WebDAV |
| Drive mounter | `mounter.fake.invalid` | rclone rc; Team Folders appear as directories under `/mnt/nextcloud-mounts` |
| Triplestore | `triplestore.fake.invalid` | OpenGDB proxy (RDF4J): token, users, repositories, empty SPARQL results |
| WebProtégé | `webprotege.fake.invalid` | projects, revisions, settings, collaborators, ontology download |
| Portainer | `portainer.fake.invalid` | stacks, containers (always running and healthy), exec, images, volumes |
| JupyterHub | `jupyterhub.fake.invalid` | hub users and their server |
| WissKI | `*.wisski.fake.invalid` | health check and pages |

## Environment

Set in the container that runs Drupal:

```
FAKE_SODA_SCS_MANAGER_ALLOWED=1
NEXTCLOUD_MOUNTER_RC_URL=https://mounter.fake.invalid
JUPYTERHUB_SCS_MANAGER_API_TOKEN=fake
NEXTCLOUD_PROJECT_MOUNT_USER=fake
NEXTCLOUD_PROJECT_MOUNT_APP_PASSWORD=fake
```

and a writable `/mnt/nextcloud-mounts` (the dev-manager mounts a tmpfs).

## A missing fake

Watch the log for `No fake for`: the entry names method, host and path. Add
the route to `FakeServiceResponder::routes()` with the answer the calling
code reads (see the request action class that builds it).
