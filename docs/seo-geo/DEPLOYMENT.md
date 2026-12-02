# Deployment

The public-web package can be staged locally without route activation in production:

~~~sh
python hosting/public-web/stage.py /path/to/a/new/local-web-root --enable
~~~

Serve that directory with Apache, PHP 8.1+ with XMLWriter, mod_rewrite and directory AllowOverride. The script stages the existing landing/brand assets and rules. Use a current Flutter build in web-app/ to test real app navigation. For rollback testing, omit the flag at stage time or remove madar-public/.enabled in the isolated web root. The local package emits production canonical URLs. Use isolated or authenticated staging.

Training crawler blocks for GPTBot and Google-Extended are emitted by default. Set MADAR_TRAINING_CRAWLERS=allow in the PHP environment to remove those blocks. Other search crawlers, including OAI-SearchBot, can read public content under the general rule. Decide actual production policy as part of rollout review.

Production deployment requires adding the gated rules to the existing managed Apache block. Promoting a generated local .htaccess wholesale would discard host-specific settings.

1. Verify running Apache/PHP, CDN, route availability and staged tests. Exercise both flag states.
2. Use the shared Hostinger lock. Back up affected files and root Apache configuration. Back up SQLite consistently before any later schema migration.
3. Install staged files and assets before atomically activating exact namespaces. Preserve independent Apache rules and private storage.
4. Smoke-test Flutter root and deep links, admin, published feeds, privacy, asset links, APK and media, public HTML, canonicals, robots, sitemap and 404.
5. Roll back any critical failure. Web-only deployment requires no APK release. See [Rollback](ROLLBACK.md).
