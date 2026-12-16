---
title: Advanced
menu_order: 80
meta_description: Testing your app with a fake network, adding a network driver, and the guard on outbound requests to admin-supplied hosts.
---

# Advanced

Guides for going beyond the shipped networks and everyday publishing.

- [Testing your app](advanced/testing-your-app.md): use `FakeSocialNetwork` to test publishing, threads, failures, retries, connect flows and teardown without calling a network.
- [Adding a network](advanced/adding-a-network.md): build a driver for another network, from its credentials and limits to classifying failures and registering it.
- [Outbound HTTP](advanced/outbound-http.md): how requests to hosts an admin types in are kept off your private network, and how to use `SafeHttp` yourself.
