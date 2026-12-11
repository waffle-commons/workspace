# Waffle Commons Workspace

**Important:** This repository is **NOT** a library intended for end-users of the Waffle framework.
It is the central **development and integration environment** for contributors working on
the Waffle framework (`waffle-commons/waffle`) and its related components (`waffle-commons/*`).

It is a **submodule of the [`waffle-commons/monorepo`](https://github.com/waffle-commons/monorepo) umbrella** and is normally obtained as part of it (see [Setup](#setup)) — it is not used standalone, because its Composer path repositories point at sibling components (`../cache`, `../config`, …).

If you want to **build an application** with Waffle, use the official skeleton instead:

```shell
composer create-project waffle-commons/skeleton:0.1.0-beta7 my-waffle-app
```

Name the version: until `1.0.0` every release is a beta, and Composer offers only stable releases unless you name one. Without PHP on your machine, the skeleton's [`create-project.sh`](https://github.com/waffle-commons/skeleton#create-a-new-project) does the same with Docker only.

## Purpose

This workspace serves several key functions for Waffle development:
1. **Orchestration:** Manages the Docker development environment (FrankenPHP, PHP extensions, Xdebug, Composer).
2. **Local Linking:** Its `composer.json` declares Composer `path` repositories for every `waffle-commons/*` package (all pointing at `../<component>`), so the test app builds against your **local** checkouts without publishing anything.
3. **Integration Testing:** Provides a realistic application-like environment to run tests that span the core framework and its components.
4. **Consistency:** Ensures all contributors use the same base development environment.

## Prerequisites

- Git
- Docker & Docker Compose
- PHP >= 8.5 + Composer (optional on the host — everything runs inside the container; handy for host-side Composer operations)

> **Never run PHP on the host.** Every PHP / Composer / Mago / PHPUnit command runs **inside the `waffle-dev` container**. The `wfl` CLI (below) wraps this for you.

## Setup

The supported path is to clone the **umbrella monorepo** (which checks out `workspace` and every component as submodules) and let `wfl` bootstrap everything.

```shell
# 1. Clone the monorepo with all submodules
git clone --recurse-submodules git@github.com:waffle-commons/monorepo.git
cd monorepo

# 2. Bootstrap: init submodules, boot Docker, install git hooks, symlink `wfl` to ~/.local/bin
./bin/wfl init

# 3. Install the workspace's dependencies inside the container (creates the vendor/ symlinks)
wfl run workspace composer install
```

Because `workspace/composer.json` **already declares a `path` repository for every component**, `composer install` symlinks `workspace/vendor/waffle-commons/*` straight to your local `../<component>` checkouts — there is nothing to hand-edit. Verify with:

```shell
ls -l workspace/vendor/waffle-commons/    # entries should be symlinks → ../../<component>
```

> The whole monorepo directory is mounted into the container at `/waffle-commons`. The primary container is `waffle-dev`; Redis is `waffle-redis`.

## The `wfl` developer CLI

`wfl` (`bin/wfl` at the monorepo root) is the host-side wrapper around `docker compose` / `composer` / `mago` / PHPUnit. After `wfl init` symlinks it into `~/.local/bin`, it is available globally; from inside this submodule you can also invoke `bin/wfl` (a thin shim that forwards to the umbrella binary).

| Command | Description |
| :--- | :--- |
| `wfl up` / `wfl down` | `docker compose up -d` / `down`. |
| `wfl status` | Active PHP profile + container states. |
| `wfl shell [component]` | Open a shell in the container (`cd`'d into the component). |
| `wfl run <component> <cmd…>` | Run an arbitrary command in a component (e.g. `wfl run workspace composer install`). |
| `wfl mago [component]` | `composer mago` (fmt + lint + analyze + guard) for a component. |
| `wfl test [component]` | `composer tests` for a component. |
| `wfl igor` | Monorepo-wide Igor worker-safety / memory-leak audit (0 KO required). |
| `wfl compare-audit [comp…]` | SEC-03 gate: ban naive `===` / `!==` on secret/token/HMAC sites (must use `hash_equals()`). |
| `wfl check:all [--with-tests]` | Parallel `composer mago` across every component (add `--with-tests` for PHPUnit). |
| `wfl monorepo:sync [--fix]` | Report (or `--fix` align) `waffle-commons/*` version constraints across components. |
| `wfl academy:test [--lab=…]` | Run the Waffle Academy labs PHPUnit suite (`academy/labs`). |
| `wfl debug` / `wfl bench` | Switch the PHP profile (Xdebug-on vs JIT-on) and restart. |
| `wfl link <consumer> <provider>` | Wire `<consumer>` to build against your local `<provider>` checkout. |
| `wfl unlink <consumer> <provider>` | Undo a `link`. |
| `wfl components` / `wfl help` | List components / print help. |

See the [`wfl` reference](https://github.com/waffle-commons/documentation/blob/main/reference/wfl.md) for the full surface.

## Usage

- **Web server:** the workspace test app is served at **`https://localhost:8443`** (HTTPS, self-signed) or **`http://localhost:8080`** — accept the self-signed certificate generated by Caddy.
- **Run a component's checks** (preferred, `wfl` infers the component from your directory):

  ```shell
  wfl test waffle        # composer tests for waffle-commons/waffle
  wfl mago routing       # fmt + lint + analyze + guard for waffle-commons/routing
  wfl test workspace     # the cross-component integration suite
  ```

- **The underlying form** (what `wfl` runs for you — the canonical invocation from `CLAUDE.md`):

  ```shell
  docker exec -it -w /waffle-commons/waffle waffle-dev composer tests
  docker exec -it -w /waffle-commons/workspace waffle-dev composer update
  ```

- **Open a shell:**

  ```shell
  wfl shell workspace          # or: docker exec -it -w /waffle-commons/workspace waffle-dev bash
  ```

- **Stop the environment:**

  ```shell
  wfl down                     # or: docker compose down
  ```

## Development workflow

1. Start the environment: `wfl up`.
2. Edit code in any component checkout (`cache/`, `routing/`, `data/`, …). Changes are reflected in the container instantly via the volume mount, and across components via the path-repo symlinks.
3. Gate the components you touched: `wfl mago <component> && wfl test <component>`.
4. Validate the integration: `wfl test workspace` (and/or hit the web server).

### Linking local components

The `workspace` is **Option 3** of the cross-component linking model: its path repos are committed on purpose, so the integration app always builds against your live local code. For a focused change to a single *component* repo (not the workspace), prefer `wfl link <consumer> <provider>` over hand-editing `composer.json`, and `wfl unlink` before you open the PR. See [How-To: Work on multiple components locally](https://github.com/waffle-commons/monorepo/blob/main/docs/how-to/work-on-multiple-components-locally.md).

## Environment variables

The workspace `AppKernelFactory` follows the same wiring as the skeleton — `.env` is parsed by `DotEnv` and merged with the live process environment via `array_merge((new DotEnv($root))->load(), getenv())`. Because `array_merge` is rightmost-wins on string keys, **any variable exported by Docker / `docker-compose.yml` / your shell silently overrides the value in `.env`** (Twelve-Factor convention).

When integration-testing changes to the `config` package or to `AppKernelFactory`, keep an eye on the OS-vs-`.env` precedence: a stale `APP_ENV=dev` in your shell will override `.env`'s value for every `docker exec` invocation. See [`documentation/how-to/configuration.md`](https://github.com/waffle-commons/documentation/blob/main/how-to/configuration.md) for the full merge semantics and the `APP_DEBUG`/`DEBUG` type-normalization caveat.

> **Auth secrets.** `workspace/.env.example` ships `WAFFLE_AUTH_SECRET` (the RFC-021 bridge HMAC secret — shared with the `legacy-backend` monolith via `docker-compose.yml` so it can verify assertions) and `WAFFLE_DEMO_API_KEY` (the demo `X-Api-Key` service account, empty by default: the scheme stays off until you generate a key). Both are consumed by `waffle.auth.*` in `config/app.yaml`; the committed values are placeholders the key rule refuses, so dev and test fall back to a random secret and production refuses to boot.

> **Logs.** Every logger of the application comes from `Workspace\Factory\LoggerFactory`: it writes to standard error (what Docker collects), or to the stream or file that `WAFFLE_LOG_STREAM` names in the process environment (not in `.env`); a relative path starts at the workspace root. During the tests, `phpunit.xml` points it at `var/log/test.log`, emptied at each run, so the negative tests no longer bury PHPUnit's output; `WAFFLE_LOG_STREAM=php://stderr vendor/bin/phpunit` shows them again.

### Bridge interop

Sharing `WAFFLE_AUTH_SECRET` is not enough for another service of the bridge to verify the workspace's assertions and tokens: the workspace never signs with the secret itself, only with the keys it derives from it (`Workspace\Factory\SecretFactory::authKeys()`), the same keys the skeleton derives from the same root. A peer that signs or verifies with the raw secret, as a service on the plain `waffle-commons/auth` library does, rejects them, and the workspace rejects its assertions. Each peer must either:

- **derive the same per-purpose keys**: `hash_hkdf('sha256', $secret, 32, $label)`, with `$secret` the value of `WAFFLE_AUTH_SECRET` and one label per purpose:

  | Purpose | Label |
  | ------- | ----- |
  | `X-Wfl-Assert-User` assertions (and the client IP hash) | `waffle-commons/auth/assertion/v1` |
  | HS256 Bearer JWTs | `waffle-commons/auth/jwt-hs256/v1` |
  | OAuth transaction cookie | `waffle-commons/auth/oauth-transaction/v1` |
  | CSRF tokens (on `APP_SECRET`, not shared) | `waffle-commons/csrf/v1` |

  The `legacy-backend` monolith (`docker/legacy/public/router.php`) is such a peer: it derives the assertion key from the `WAFFLE_AUTH_SECRET` that `docker-compose.yml` hands it.

- **or share an explicit key for one purpose**: `WAFFLE_AUTH_ASSERTION_SECRET`, `WAFFLE_AUTH_JWT_SECRET` or `WAFFLE_AUTH_OAUTH_SECRET` override the derived key of their purpose only, and every peer that exchanges that purpose receives the same value (`docker-compose.yml` passes `WAFFLE_AUTH_ASSERTION_SECRET` to the monolith too).

The workspace has **no legacy flag**: unlike the skeleton, it has no `waffle.auth.legacy_raw_assertion_key` and no fallback that lets a key equal the raw root. In production, an override equal to `WAFFLE_AUTH_SECRET`, two equal keys, or a key (the root included) equal to `APP_SECRET` or `WAFFLE_CSRF_SECRET` abort boot; dev and test keep the keys and log a warning. A peer that still signs assertions with the raw secret therefore cannot talk to the workspace as is: give both sides a separate, random `WAFFLE_AUTH_ASSERTION_SECRET` (`openssl rand -hex 32`), or make the peer derive its keys.

> **Database & migrations.** The workspace ships the RFC-022 `waffle.database.*` config and a sample `migrations/` script with its down script. Apply them inside the container with `docker exec -it -w /waffle-commons/workspace waffle-dev php bin/waffle db:migrate`; `make:migration <Name>`, `db:status` and `db:rollback [--steps=N]` complete the cycle (`[OPS-03]`). The `waffle-mysql` and `waffle-mariadb` services exist only for the `data` component's live migration round trip; the app runs on `waffle-postgres`. See [How to: Database Migrations](https://github.com/waffle-commons/documentation/blob/main/how-to/database-migrations.md).

> **Queue worker.** `bin/waffle queue:work` handles the messages of the Redis Streams queue (`waffle.queue.*` in `config/app.yaml`, on the `waffle-redis` service). Its demo handler, `Workspace\Queue\EmailHandler`, takes each queued `Email` to `Workspace\Mailer\LogMailer`, which writes it to the log instead of sending it. Run it with `docker exec -it -w /waffle-commons/workspace waffle-dev php bin/waffle queue:work -v`; Ctrl+C stops it once the message in flight is settled. Nothing in the HTTP app dispatches messages yet: code that starts background work takes `QueueDispatcherInterface`, which the Redis Streams driver implements.

## Contribution

This repository is intended for contributors to the Waffle ecosystem **ONLY**. Please refer to the `CONTRIBUTING.md`
file in the specific repository (`waffle-commons/waffle`, `waffle-commons/*`) you wish to contribute to.

***

> [![Discord](https://img.shields.io/discord/755288001592033391?color=7289da&label=discord&logo=discord&style=for-the-badge)](https://discord.gg/eKgywnfXr2)<br />
> *Join the core team and contributors on Discord to shape the future of cloud-native PHP.*

***

## License

This project is licensed under the MIT License. See the [LICENSE.md](./LICENSE.md) file for details.
