# Progress

| Slice | State | Evidence |
|---|---|---|
| SEO-01 audit and reusable discovery engine | Merged | [PR #161](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/161), independent review, PHP tests and passing [CI](https://github.com/abdulrahmanal-saeed/madar-al-huda/actions/runs/47115990977) |
| SEO-02 public HTML, robots and sitemap | Merged | [PR #162](https://github.com/abdulrahmanal-saeed/madar-al-huda/pull/162), independent review, Apache and sitemap tests, passing [CI](https://github.com/abdulrahmanal-saeed/madar-al-huda/actions/runs/47116303235) |
| SEO-03 Quran, adhkar and Names of Allah | In progress | [Adapter scope and publication evidence](CATALOG_ADAPTERS.md). Local integrity and publication-gate tests passed. |
| SEO-04–SEO-10 | Planned | See [Implementation plan](IMPLEMENTATION_PLAN.md) |

Production routing remains on the audited baseline. Search ownership, new-catalog web rights, Hostinger staging and publication evidence remain open.

Lighthouse 13.7.0 in local mobile emulation measured LCP 0.9 seconds and CLS 0 on each hub after changing late font swaps to optional loading. This is a staging lab result. Live traffic and field Core Web Vitals are still unmeasured.
