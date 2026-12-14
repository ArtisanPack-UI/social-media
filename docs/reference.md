---
title: Reference
menu_order: 85
---

# Reference

Lookup material for the package. Split it into pages in a `reference/` folder once it grows.

## Configuration

Every key in `config/social-media.php`.

| Key | Default | Description |
|---|---|---|
| `queue.connection` | `null` (env `SOCIAL_QUEUE_CONNECTION`) | Queue connection for every package job. `null` uses the application default. |
| `queue.name` | `null` (env `SOCIAL_QUEUE`) | Queue name for every package job. `null` uses the connection's default queue. |
