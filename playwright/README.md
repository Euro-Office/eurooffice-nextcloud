<!--
  - SPDX-FileCopyrightText: 2026 Nextcloud GmbH or a Nextcloud affiliate company and Euro-Office contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Playwright end-to-end tests

`npm run test:e2e` builds nothing: run `npm run build` and `composer install --no-dev` first. It starts Nextcloud (`SERVER_BRANCH`, default `stable34`) with this app and a document server container, or reuses a running one.

Smoke subset (edit and save, stale editor session) against a given document server image. Stop running containers first, otherwise they are reused:

```sh
DOCUMENTSERVER_IMAGE=ghcr.io/euro-office/documentserver:nightly npx playwright test --grep @smoke
```

| Variable | Default |
| --- | --- |
| `DOCUMENTSERVER_IMAGE` | `ghcr.io/euro-office/documentserver:latest` |
| `NEXTCLOUD_PORT` | `8089` |
| `DOCUMENTSERVER_PORT` | `8099` |
| `SERVER_BRANCH` | `stable34` |
