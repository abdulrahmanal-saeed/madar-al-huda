# Deployment

The public-web package can be staged locally without route activation in production:

~~~sh
python hosting/public-web/stage.py /path/to/a/new/local-web-root --enable
~~~

Serve that directory with Apache, PHP 8.1+ with XMLWriter, mod_rewrite and directory AllowOverride. The script stages the existing landing/brand assets and rules. Use a current Flutter build in web-app/ to test real app navigation. For rollback testing, omit the flag at stage time or remove .madar-site-on in the isolated web root (M6: the switch lives beside the deployed folders). The local package emits production canonical URLs. Use isolated or authenticated staging.

The staged default blocks GPTBot and Google-Extended. Set MADAR_GPTBOT=allow or MADAR_GOOGLE_EXTENDED=allow independently in the PHP environment. The general rule permits search crawlers, including OAI-SearchBot. Google-Extended also controls grounding in the Gemini app. Review site rights and set the production policy for each provider during rollout. [Google controls](https://developers.google.com/search/docs/fundamentals/gen-ai-controls), [OpenAI crawlers](https://developers.openai.com/api/docs/bots)

Production deployment requires adding the gated rules to the existing managed Apache block. Promoting a generated local .htaccess wholesale would discard host-specific settings.

1. Verify running Apache/PHP, CDN, route availability and staged tests. Exercise both flag states.
2. Use the shared Hostinger lock. Back up affected files and root Apache configuration. Back up SQLite consistently before any later schema migration.
3. Install staged files and assets before atomically activating exact namespaces. Preserve independent Apache rules and private storage.
4. Smoke-test Flutter root and deep links, admin, published feeds, privacy, asset links, APK and media, public HTML, canonicals, robots, sitemap and 404.
5. Roll back any critical failure. Web-only deployment requires no APK release. See [Rollback](ROLLBACK.md).
