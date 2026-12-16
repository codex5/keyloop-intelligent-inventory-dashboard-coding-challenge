# Smart Inventory

Keyloop technical assessment, **Scenario B: The Intelligent Inventory Dashboard**: a live view of a dealership's vehicle stock, automatic flagging of aging stock (more than 90 days), and a persisted log of actions for each aging vehicle, behind a login.

This repository holds two independent implementations. Each has its own Docker setup, documentation, design document and tests; pick either one and follow its README.

| Folder | Stack | Start here |
|---|---|---|
| [`python-fastapi/`](python-fastapi/) | Python, FastAPI, PostgreSQL | [python-fastapi/README.md](python-fastapi/README.md) |
| [`laravel-vue/`](laravel-vue/) | Laravel (PHP), Vue 3, PostgreSQL | [laravel-vue/README.md](laravel-vue/README.md) |

Quick start, from the folder you chose:

```bash
docker compose up --build
```

Continuous integration for both is in [`.github/workflows/ci.yml`](.github/workflows/ci.yml).
