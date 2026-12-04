# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

---

## [1.0.0] - 2026-12-05

### Added
- Stabilize the documented Pusher Channels WebSocket protocol v7 subset.
- Add signed HTTP event triggering for public, private, and presence channels.
- Enforce bounded message, connection, channel, and request sizes.
- Test protocol flows, signatures, malformed requests, and process cleanup.

### Limitations
- Keep subscriptions in one process and require exactly one worker.
- Leave cross-process fan-out, encrypted and cache channels, user authentication endpoints, webhooks, and batch event triggering unsupported.

---

## [0.1.0] - 2026-11-23

### Added
- Publish a documented subset of Pusher Channels WebSocket protocol v7 and the signed HTTP event trigger endpoint.
- Support public, signed private, and presence channel subscriptions, with client events disabled by default.
- Add protocol, signature, and loopback integration coverage.

### Limitations
- Keep subscription state in one process and require one worker; cross-process fan-out and full hosted-service parity are not included.
- Require the host application to authenticate users and configure TLS, origin policy, and network exposure.

## [0.1.0] - 2026-11-23

### Added
- Publish a documented subset of Pusher Channels WebSocket protocol v7 and the signed HTTP event trigger endpoint.
- Support public, signed private, and presence channel subscriptions, with client events disabled by default.
- Add protocol, signature, and loopback integration coverage.

### Limitations
- Keep subscription state in one process and require one worker; cross-process fan-out and full hosted-service parity are not included.
- Require the host application to authenticate users and configure TLS, origin policy, and network exposure.
