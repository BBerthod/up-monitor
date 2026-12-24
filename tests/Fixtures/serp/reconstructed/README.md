These are reconstructed DataForSEO envelopes around the normalized result rows
returned by production GET `/tracked-keywords/{id}/serp/latest` on 2026-12-08,
about 05:22 UTC. They are **not raw provider responses**. Task ids and the outer
status envelope are test scaffolding; no unavailable request metadata is invented.
The items preserve ranks, types, domains, URLs, titles and duplicates exactly;
`is_ours` is removed because it is computed by the recorder. Missing provider
fields (breadcrumbs, nested feature blocks, check_url, task.data) cannot be recovered.
They establish what the parser/recorder does with the persisted observations,
not why Google/DataForSEO returned those observations.
