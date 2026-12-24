# Changelog

## 1.0.0 - 2026-12-25

First public release.

- Routes compile to plain PHP code; there is no matching loop at request time.
- Static routes, `{placeholders}`, regex constraints, placeholders mixed with
  text (`report-{id}.pdf`) and trailing catch-alls (`{path*}`).
- `404` and `405` results, with the list of allowed methods, and automatic
  `HEAD` to `GET` fallback.
- Compiled route files for production, and in-memory routing for development.
- Attribute-based registration with `Router::attach()`.
