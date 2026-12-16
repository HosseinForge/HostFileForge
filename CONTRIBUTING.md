# Contributing

Keep changes focused. Use Python and PHP for existing loopback tests and Node for JavaScript syntax checks. Create temporary synthetic fixtures and refer to [architecture](docs/en/architecture.md) before changing transfer, journal, reservation or identity logic.

Add matching English and Persian catalog entries when introducing visible text. Browser outputs must be escaped in HTML or assigned through text nodes. Preserve the format of stored status, paths, identifiers and hashes.

Run `python tests/mission07.py Configuration` and relevant integration tests. Note which PHP and OS combinations were actually exercised in the change description. See [SECURITY.md](SECURITY.md) for private vulnerability reporting.
