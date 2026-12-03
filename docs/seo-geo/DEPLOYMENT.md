# Deployment

The foundation introduces source code without route activation. Stage the PHP package before authorizing live routing.

1. Verify running Apache/PHP, CDN, route availability and staged tests. Exercise both flag states.
2. Use the shared Hostinger lock. Back up affected files and root Apache configuration. Back up SQLite consistently before any later schema migration.
3. Install staged files and assets before atomically activating exact namespaces. Preserve independent Apache rules and private storage.
4. Smoke-test Flutter root and deep links, admin, published feeds, privacy, asset links, APK and media, public HTML, canonicals, robots, sitemap and 404.
5. Roll back any critical failure. Web-only deployment requires no APK release. See [Rollback](ROLLBACK.md).
