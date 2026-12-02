# Search integrations and measurement

Status on 2026-12-03: account ownership, sitemap submission and notification keys pending.

1. Verify the HTTPS URL-prefix property in Search Console with an approved method. A domain property needs DNS access. Preserve existing verification files. [Google Search Console](https://search.google.com/search-console/about)
2. After authorized activation, submit the live sitemap. Inspect both locales, one old canonical and one withdrawn URL. Record indexing, impressions, clicks, CTR, queries, landings and country. Group by URL locale. [Localized versions](https://developers.google.com/search/docs/specialty/international/localized-versions)
3. Verify the site in Bing. Submit the sitemap and provision a host-scoped IndexNow key when authorized. Submit eligible changes asynchronously and review errors and retries. [Bing Webmaster Tools](https://www.bing.com/webmasters), [IndexNow](https://www.indexnow.org/)
4. Maintain discovery and training preferences independently. OpenAI uses separate search and training crawlers. Google AI features follow existing search eligibility guidance. [OpenAI crawlers](https://developers.openai.com/api/docs/bots), [Google AI guidance](https://developers.google.com/search/docs/fundamentals/ai-optimization-guide)
5. Validate initial HTML and Schema.org. Use Rich Results Test for supported types and keep Lighthouse lab data apart from field results. [JavaScript SEO](https://developers.google.com/search/docs/crawling-indexing/javascript/javascript-seo-basics), [Schema validator](https://validator.schema.org/), [Rich Results Test](https://search.google.com/test/rich-results), [PageSpeed Insights](https://pagespeed.web.dev/), [Web Vitals](https://web.dev/articles/vitals)
6. Measure citations where connected reports supply them. Add optional first-party download metrics only with authorized privacy settings. [Bing AI Performance](https://www.bing.com/webmasters/help/ai-performance-9f8e7d6c)
