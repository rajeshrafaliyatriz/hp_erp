<?php

/*
|--------------------------------------------------------------------------
| AI Signals Engine
|--------------------------------------------------------------------------
|
| Everything an operator may want to change without touching code. The AI
| provider, model and key are NOT here: signals call `AiModelClient` under the
| `signals` module, so they resolve through the same AI Providers
| configuration as every other AI feature (see config/ai.php).
*/

return [
    'permissions' => [
        // Sales & Marketing unification, Phase 2: when true, Signals routes
        // are gated by the admin-configurable tblgroupwise_rights_g2g matrix
        // (via App\Support\ModuleGate::signals()) instead of the blunt
        // profile:admin,hr / profile:admin,hr,manager role gate. OFF by
        // default - flipping it needs no code deploy, only a config:cache +
        // restart. See Docs/sales-marketing-merge/00-PROGRESS.md.
        'use_menu_rights' => filter_var(env('SIGNALS_USE_MENU_RIGHTS', false), FILTER_VALIDATE_BOOLEAN),
    ],

    // Master switch for the daily scheduled run. Manual generation is unaffected.
    'schedule_enabled' => (bool) env('SIGNALS_SCHEDULE_ENABLED', true),

    // 24-hour HH:MM, interpreted in `timezone`.
    'schedule_time' => env('SIGNALS_SCHEDULE_TIME', '10:00'),
    'timezone' => env('SIGNALS_TIMEZONE', 'Asia/Kolkata'),

    // Optional comma-separated sub_institute_ids. Empty = every organisation that
    // has at least one active department.
    'tenants' => array_values(array_filter(array_map('trim', explode(',', (string) env('SIGNALS_TENANTS', ''))))),

    // Queue the Signals jobs run on. A dedicated queue keeps a `queue:work --queue=signals`
    // worker from executing unrelated jobs waiting on the default queue.
    'queue' => env('SIGNALS_QUEUE', 'signals'),

    // The AI module the call is metered and resolved under.
    // Signals has its own AI module. An organisation that configured `analytics_ai` before
    // that existed keeps it until a `signals` configuration is saved (see SignalsAiModule).
    'ai_module' => env('SIGNALS_AI_MODULE', 'signals'),
    'ai_module_legacy' => 'analytics_ai',
    // Opportunity cards are evidence-rich JSON; leave enough room for a useful 5–10-card batch.
    'max_output_tokens' => (int) env('SIGNALS_MAX_OUTPUT_TOKENS', 8192),
    'temperature' => (float) env('SIGNALS_TEMPERATURE', 0.2),
    // Gemini thinking-token budget for signal JSON calls. 0 turns thinking off so the output
    // budget is not used up before the JSON is written; null leaves the model default.
    'thinking_budget' => env('SIGNALS_THINKING_BUDGET', 0),
    'ai_attempts' => (int) env('SIGNALS_AI_ATTEMPTS', 2),

    // LLM response cache (StructuredAi). Reused only when tenant, prompt version, provider+model, options and the exact input are all identical.
    // 0 disables. Only call sites that pass a PROMPT_VERSION are cached. Stored in the default Laravel cache; no schema.
    'ai_cache' => [
        'ttl_minutes' => (int) env('SIGNALS_AI_CACHE_TTL_MINUTES', 60),
    ],

    // Optional cheaper model (same provider and credential as the tenant's configuration) for cosmetic / low-stakes calls only: the card
    // rewrite and search-query expansion. Empty (default) = every call uses the tenant's configured model, exactly as before.
    'ai_light_model' => env('SIGNALS_AI_LIGHT_MODEL', ''),

    // Caps that bound cost and prompt size.
    'max_signals_per_run' => (int) env('SIGNALS_MAX_PER_RUN', 8),
    'max_departments_in_prompt' => (int) env('SIGNALS_MAX_DEPARTMENTS', 40),

    // A signal with the same department + type + title inside this window is a
    // repeat and is not stored again (dismissed ones included).
    'dedupe_window_days' => (int) env('SIGNALS_DEDUPE_DAYS', 14),

    // Two descriptions of the same buyer + trigger that share at least this share of their words are the same event.
    'dedupe_similarity' => (float) env('SIGNALS_DEDUPE_SIMILARITY', 0.6),

    // Search budget for discovery (config/signals_icp.php holds the searches themselves).
    // A product has no ICP of its own: its readiness and its whole-product runs come from its sub-products' ICPs. The ICP once stored against a
    // product itself is read (for runs, readiness and sub-product qualification) only while this is true. Off by default.
    'legacy_product_icp' => (bool) env('SIGNALS_LEGACY_PRODUCT_ICP', false),

    'discovery' => [
        // The model may propose this many follow-up searches from what the first round found. One round, never recursive. 0 = off.
        'followup_queries' => (int) env('SIGNALS_FOLLOWUP_QUERIES', 4),
        // A search already run for this organisation within this many hours is not paid for again. 0 = off.
        'query_cache_hours' => (int) env('SIGNALS_QUERY_CACHE_HOURS', 4),
        // Pages that cannot be about an Indian school (no education word, or foreign and nothing Indian) are not sent to the model.
        'screen_off_topic' => (bool) env('SIGNALS_SCREEN_OFF_TOPIC', true),
        // Searches written from each CHILD product's stored record (what it solves, its features, who it is sold to), added to the ICP catalogue's
        // and the named accounts' searches on every run, rotating through the children. 0 = off (the earlier behaviour). Each is one paid search.
        'child_product_queries' => (int) env('SIGNALS_CHILD_PRODUCT_QUERIES', 2),
        // Maximum relevant child links to follow from discovered pages (tenders, circulars, announcements, official sites). 0 = off.
        'max_linked_pages' => (int) env('SIGNALS_DISCOVERY_MAX_LINKED_PAGES', 2),
    ],

    // Direct reading of a target school's OWN verified website (OfficialSiteDiscovery). Bounded: never a crawl.
    'official_site' => [
        'max_pages' => (int) env('SIGNALS_OFFICIAL_MAX_PAGES', 6),           // home page + the best 5 internal pages
        'max_schools_per_run' => (int) env('SIGNALS_OFFICIAL_MAX_SCHOOLS', 3),
        'timeout' => (int) env('SIGNALS_OFFICIAL_TIMEOUT', 8),
        'delay_ms' => (int) env('SIGNALS_OFFICIAL_DELAY_MS', 300),
        'recheck_hours' => (int) env('SIGNALS_OFFICIAL_RECHECK_HOURS', 12),  // a page fetched within this many hours is not fetched again
    ],

    // Minimum minutes between two manual runs for one organisation.
    'manual_cooldown_minutes' => (int) env('SIGNALS_MANUAL_COOLDOWN_MINUTES', 5),

    // A run row still "running" after this long is treated as dead.
    // TEMPORARY demonstration aid (signals:demo-fixture import). Off unless a person switches it on for a demonstration, and off again afterwards.
    'demo_fixture' => ['enabled' => (bool) env('SIGNALS_DEMO_FIXTURE_ENABLED', false)],

    'stale_run_minutes' => (int) env('SIGNALS_STALE_RUN_MINUTES', 15),

    // A run is bounded in time, whatever the providers do. Optional steps (more searches, more pages, follow-up and rewrite AI calls) stop once the
    // run has used their share of this budget, and the run finishes as "partial" with a note, instead of hanging. The queue job's own limit (900 s)
    // is the backstop, so keep this well below it.
    'run_budget_seconds' => (int) env('SIGNALS_RUN_BUDGET_SECONDS', 600),
    // One AI request may take this long (seconds). A timed-out request is NOT retried: retrying a timeout doubles the wait. (The provider default,
    // DeepSeek's 600 s, let a single call block a run for many minutes.)
    'ai_timeout' => (int) env('SIGNALS_AI_TIMEOUT', 90),
    // A queued run that no worker has started after this many seconds is closed as failed (worker_not_running) instead of spinning forever.
    'queue_pickup_seconds' => (int) env('SIGNALS_QUEUE_PICKUP_SECONDS', 180),
    // How long the per-organisation run lock may be held if its holder dies (a killed worker never releases it). Above the 900 s job limit.
    'run_lock_seconds' => (int) env('SIGNALS_RUN_LOCK_SECONDS', 1000),

    'types' => [
        'risk' => 'Risk',
        'opportunity' => 'Opportunity',
        'requirement' => 'Requirement',
        'compliance' => 'Compliance',
        'capacity' => 'Capacity',
        'structure' => 'Structure',
        'data_quality' => 'Data Quality',
    ],

    // External research is optional and OFF until a provider is configured.
    // Only drivers registered in ResearchProviderFactory can be selected.
    'research' => [
        'enabled' => (bool) env('SIGNALS_RESEARCH_ENABLED', false),
        'driver' => env('SIGNALS_RESEARCH_DRIVER', 'none'),
    ],
    /*
    |--------------------------------------------------------------------------
    | Company opportunity research (daily) — web search provider
    |--------------------------------------------------------------------------
    |
    | An LLM has no live web access. Research needs a real search API. Supported
    | drivers: `tavily`, `brave`. `none` (the default) means research is unavailable
    | and the UI says so; nothing is ever fabricated in its place.
    | Keys are read from the backend environment only.
    */
    'web_search' => [
        'driver' => env('SIGNALS_SEARCH_DRIVER', 'none'),
        'tavily_key' => env('TAVILY_API_KEY'),
        // More Tavily keys (comma separated). When one key's limit is used up the next is used; after the last, the first again once its rest ends.
        'tavily_keys' => env('TAVILY_API_KEYS'),
        'tavily_key_rest_hours' => (int) env('SIGNALS_TAVILY_KEY_REST_HOURS', 6),
        'brave_key' => env('BRAVE_SEARCH_API_KEY'),
        // SearXNG. An organisation can also choose it and enter its own address on the Connectivity screen. SIGNALS_SEARXNG_URL is the server's
        // own instance (may be internal, never shown to users); SIGNALS_SEARXNG_ALLOWED_INTERNAL ("host:port,...") lists internal addresses that
        // an organisation may enter. See docs/searxng/README.md.
        'searxng' => [
            'url' => env('SIGNALS_SEARXNG_URL'),
            'token' => env('SIGNALS_SEARXNG_TOKEN'),
            'allowed_internal' => env('SIGNALS_SEARXNG_ALLOWED_INTERNAL', ''),
            'retries' => (int) env('SIGNALS_SEARXNG_RETRIES', 2),
            'retry_delay_ms' => (int) env('SIGNALS_SEARXNG_RETRY_DELAY_MS', 500),
            'max_pages' => (int) env('SIGNALS_SEARXNG_MAX_PAGES', 2),
            'max_bytes' => 2_000_000,
        ],
        'timeout' => (int) env('SIGNALS_SEARCH_TIMEOUT', 20),
        'min_interval_ms' => (int) env('SIGNALS_SEARCH_MIN_INTERVAL_MS', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | Evidence depth (feature flag, OFF by default)
    |--------------------------------------------------------------------------
    | With the flag off the research pipeline behaves exactly as before (per-host fetch diagnostics and the evidence maturity annotation are
    | recorded either way: they change nothing a run decides). With it on:
    |   - the first-pass page reads are ordered by how likely a page is to be readable and useful (FetchRanker), not by search order;
    |   - PDF documents (tender notices, circulars) are read as well as HTML pages;
    |   - after the model picks its candidates, the cited pages that are still search snippets are fetched before the quote is verified.
    | Never enable this in production without a separate approval.
    */
    'evidence_depth' => [
        'enabled' => (bool) env('SIGNALS_EVIDENCE_DEPTH', false),
        'cited_page_budget' => (int) env('SIGNALS_EVIDENCE_CITED_PAGES', 6),
        'pdf_max_bytes' => (int) env('SIGNALS_EVIDENCE_PDF_MAX_BYTES', 3000000),
        'max_hosts_in_diagnostics' => 40,
    ],

    // Second-source verification of candidates graded "verify" (named, in region, dated, trigger matched, evidence only a snippet): up to
    // `max_candidates` of them are checked against independent pages (searches and page reads are totals per run, through the existing search provider
    // and robots-respecting fetcher). Only the evidence_maturity / signal_grade annotations can change; claim_level, qualification, confidence,
    // priority and fit never do. OFF by default; off changes nothing.
    'verification' => [
        'enabled' => (bool) env('SIGNALS_VERIFICATION', false),
        'max_searches' => (int) env('SIGNALS_VERIFICATION_MAX_SEARCHES', 4),
        'max_pages' => (int) env('SIGNALS_VERIFICATION_MAX_PAGES', 6),
        'max_candidates' => 3,
    ],

    // Government source register (config/signals_gov_sources.php) for Government (B2G) runs of non-school products: each run reads the landing
    // page of up to `per_run` `usable` sources through the robots-respecting fetcher. OFF by default; off changes nothing.
    'gov_sources' => [
        'enabled' => (bool) env('SIGNALS_GOV_SOURCES', false),
        'per_run' => (int) env('SIGNALS_GOV_SOURCES_PER_RUN', 3),
    ],

    // QUALIFICATION. Off: the label is a lookup from claim_level (as before). On: it also needs a ready signal grade, corroborated or primary
    // evidence (E2 or E3) and an ICP fit of at least `min_fit`, so it is no longer the same number as confidence. Confidence is unchanged either way.
    // (Named `qualification_rule`, NOT `qualification`: the existing QualificationGate reads signals.qualification.min_fit / min_fit_for_hot.)
    'qualification_rule' => [
        'by_grade' => (bool) env('SIGNALS_QUALIFICATION_BY_GRADE', false),
        'min_fit' => (int) env('SIGNALS_QUALIFICATION_MIN_FIT', 45),
    ],

    // SURFACE THE GRADE on the existing screens, with no UI change: when on, what a signal still lacks (from its grade) is added to the list the
    // screens already show as "Not established" (assessment.unverified). Off: that list is exactly what it was.
    'surface_grade' => (bool) env('SIGNALS_SURFACE_GRADE', false),

    // DROP what the grade rejects: when on, a candidate graded `reject` is not stored (counted in the run's rejection detail as `graded_reject`).
    'drop_rejected_grade' => (bool) env('SIGNALS_DROP_REJECTED_GRADE', false),

    // MARKET BATCH TRANSFER (signals:market-batch). Import writes rows, so it is OFF unless this is true; turn it on only for the import, then off again.
    'market_batch' => [
        'enabled' => (bool) env('SIGNALS_MARKET_BATCH_ENABLED', false),
    ],

    // INDIA FIRST. With no region requested, a run is aimed at this country instead of "All Regions", and a candidate whose text names another
    // country and never India (or an Indian state or city) is rejected as outside the region. It is a run-time filter only: a run still STORES the
    // region that was requested (so signals already found are not found again as new ones), and a request that names a region always wins.
    // Set SIGNALS_DEFAULT_REGION to an empty value or `none` to go back to All Regions.
    'region' => [
        'default' => env('SIGNALS_DEFAULT_REGION', 'India'),
        'reject_named_foreign' => (bool) env('SIGNALS_REJECT_NAMED_FOREIGN', true),
    ],

    'opportunities' => [
        // Default run time (HH:MM in `timezone`); a product profile may override it.
        'default_schedule_time' => env('SIGNALS_RESEARCH_TIME', '10:00'),
        'max_queries' => (int) env('SIGNALS_RESEARCH_MAX_QUERIES', 14),
        'results_per_query' => (int) env('SIGNALS_RESEARCH_RESULTS_PER_QUERY', 6),
        'max_sources' => (int) env('SIGNALS_RESEARCH_MAX_SOURCES', 50),
        'fetch_pages' => (int) env('SIGNALS_RESEARCH_FETCH_PAGES', 12),
        'min_target' => (int) env('SIGNALS_RESEARCH_MIN_TARGET', 5),
        'max_opportunities' => (int) env('SIGNALS_RESEARCH_MAX_OPPORTUNITIES', 10),
        'default_recency_days' => (int) env('SIGNALS_RECENCY_DAYS', 60),
        'manual_cooldown_minutes' => (int) env('SIGNALS_RESEARCH_COOLDOWN_MINUTES', 10),
        // How each finding is classified for the reader (separate from WHAT happened, below).
        'signal_kinds' => [
            'requirement' => 'Requirement',
            'opportunity' => 'Opportunity',
            'risk' => 'Risk',
            'gap' => 'Gap',
            'recommendation' => 'Recommendation',
            'insight' => 'Insight',
        ],
        'categories' => [
            'expansion' => 'Expansion',
            'hiring' => 'Hiring',
            'technology_change' => 'Technology change',
            'funding' => 'Funding',
            'regulatory' => 'Regulatory / compliance',
            'project' => 'New project / initiative',
            'leadership_change' => 'Leadership change',
            'pain_point' => 'Stated pain point',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Manual ingestion
    |--------------------------------------------------------------------------
    */
    'ingestion' => [
        'disk' => env('SIGNALS_INGESTION_DISK', 'local'),   // must be a PRIVATE disk
        'max_upload_kb' => (int) env('SIGNALS_INGESTION_MAX_KB', 20480),
        'max_chars' => (int) env('SIGNALS_INGESTION_MAX_CHARS', 300000),
        'chunk_chars' => (int) env('SIGNALS_INGESTION_CHUNK_CHARS', 30000),
        'max_chunks' => (int) env('SIGNALS_INGESTION_MAX_CHUNKS', 4),
        // One paid web (Tavily) search per document/page analysis for "related news" about the organisation it identifies. OFF by default to save search quota.
        'related_news' => (bool) env('SIGNALS_INGESTION_RELATED_NEWS', false),
        // One uploaded document is read in AI calls of this many ~5,000-character sections each (a long spreadsheet gives signals from every part, not just the first answer).
        'lead_batch_blocks' => (int) env('SIGNALS_INGESTION_LEAD_BATCH_BLOCKS', 2),
        'url_max_bytes' => (int) env('SIGNALS_INGESTION_URL_MAX_BYTES', 2097152),
        'url_timeout' => (int) env('SIGNALS_INGESTION_URL_TIMEOUT', 12),
        // Total seconds for one website read (robots.txt + page + all their redirects). url_timeout bounds one fetch() call.
        'url_operation_timeout' => (int) env('SIGNALS_INGESTION_URL_OPERATION_TIMEOUT', 30),
        // Minimum gap between two page requests to the SAME host (ms). It only slows requests down: no request, page or retry is added. 0 = off.
        'min_host_interval_ms' => (int) env('SIGNALS_MIN_HOST_INTERVAL_MS', 300),
        'user_agent' => env('SIGNALS_FETCH_USER_AGENT', 'G2G-Signals-Bot/1.0'),
        // A manual document/URL analysis stuck "running" past the stale window is re-queued this many times (through the same job) before it is
        // closed as permanently failed. 2 = three attempts in all: enough to ride out a restarted worker, bounded so a poisonous source cannot loop.
        'stuck_max_retries' => (int) env('SIGNALS_INGESTION_STUCK_MAX_RETRIES', 2),
    ],

    /*
    |--------------------------------------------------------------------------
    | Market (demand-side) import
    |--------------------------------------------------------------------------
    | The structured daily-scan feed: POST /api/signals/market/import and
    | `php artisan signals:import-market`. See docs/signals-market-import-schema.md.
    */
    // Offer matching for imported signals. Readiness never changes a score.
    // Automatic daily research. OFF by default: research runs only when a person presses Generate Signals.
    'scheduled_research' => (bool) env('SIGNALS_SCHEDULED_RESEARCH', false),

    // Products the scheduled research runs for (keys from config/signals_products.php). Default: ScholarClone only.
    'products' => array_values(array_filter(array_map('trim', explode(',', (string) env('SIGNALS_PRODUCTS', 'scholarclone'))))),

    // true = skip product-offer matching for new company opportunities (default false: matching runs).
    'scholar_only' => (bool) env('SIGNALS_SCHOLAR_ONLY', false),

    'matching' => [
        // A signal is read against the product's whole stored profile (description, features, problems, customers, buying events, own words).
        'profile_overlap' => (bool) env('SIGNALS_MATCH_PROFILE_OVERLAP', true),
        // A signal is matched only to the child products of its own product line (ScholarClone signals to ScholarClone's products). false = all products.
        'limit_to_product' => (bool) env('SIGNALS_MATCH_LIMIT_TO_PRODUCT', true),
        'code_boost' => (int) env('SIGNALS_MATCH_CODE_BOOST', 25),       // per matching need code
        'segment_bonus' => (int) env('SIGNALS_MATCH_SEGMENT_BONUS', 15), // once, if the buyer segment matches
        'store_min_score' => (int) env('SIGNALS_MATCH_STORE_MIN_SCORE', 30), // import stores matches at or above this
        // When the research named one child product for a signal, the OTHER products are stored beside it only at or above this score.
        'secondary_min_score' => (int) env('SIGNALS_MATCH_SECONDARY_MIN_SCORE', 45),
    ],

    'market_import' => [
        'max_records' => (int) env('SIGNALS_MARKET_IMPORT_MAX_RECORDS', 500),
        'max_upload_kb' => (int) env('SIGNALS_MARKET_IMPORT_MAX_KB', 5120),
    ],

    /*
    |--------------------------------------------------------------------------
    | Ranked feed: the lead card's rules (one place: QualificationGate)
    |--------------------------------------------------------------------------
    | Every writer (web research, market import) passes through QualificationGate, so these
    | thresholds and word lists are enforced once. They are a starting point to tune.
    | score_total is the sum of the seven 1-5 scores (7 to 35).
    */
    // Organisations that research with the Scholar K-12 ICP pack (config/signals_icp.php) instead of the generic
    // product-profile queries. Comma-separated sub_institute_ids. Empty = nobody, so nothing changes by default.
    'icp' => [
        'scholar_k12_tenants' => array_values(array_filter(array_map('trim', explode(',', (string) env('SIGNALS_ICP_SCHOLAR_TENANTS', ''))))),
        // A repeat run on the same day takes the next slice of the search catalogue instead of repeating the same searches. Cost-neutral.
        'rotate_repeat_runs' => (bool) env('SIGNALS_ROTATE_REPEAT_RUNS', true),
        // A target school with no verified website is not searched by name (that returned social-media noise and never a signal); its search slot goes
        // to the catalogue. Set false to search every due school as before.
        'account_search_needs_website' => (bool) env('SIGNALS_ACCOUNT_SEARCH_NEEDS_WEBSITE', true),
        // Schools with no verified website that are searched by name and place (SchoolNameFallback) per run, in addition to the schools with one.
        // Each school costs up to `name_search_variants` searches. A school searched is not searched again until its recheck days pass. 0 = off.
        'name_search_slots' => (int) env('SIGNALS_NAME_SEARCH_SLOTS', 2),
        'name_search_variants' => (int) env('SIGNALS_NAME_SEARCH_VARIANTS', 1),
        // A school with no city and no state is not name-searched (the query would be ambiguous); it is counted as `missing_context`. Set false to
        // search such schools by name alone.
        'name_search_require_place' => (bool) env('SIGNALS_NAME_SEARCH_REQUIRE_PLACE', true),
    ],

    // Hard ceilings for a verification run (`signals:research --verify`). Every value must be set and positive, and may not exceed the absolute
    // ceiling in App\Domain\Signals\Run\VerifyLimits; a missing value refuses the run before any external call. Not used by ordinary runs.
    // Page fetching. Hosts listed here are never requested (their pages cannot be read by a plain request: login walls, scripted feeds); their search
    // results and snippets are still kept and shown to the model. Matched on the parsed host: the domain itself and its subdomains, nothing else.
    'fetch' => [
        'skip_hosts' => ['instagram.com', 'facebook.com', 'x.com', 'twitter.com', 'reddit.com', 'quora.com'],
    ],

    // How many times a lead card that breaks a writing rule (sentence length, jargon) is sent back to be reworded before the gate judges it.
    'card_rewrite_rounds' => (int) env('SIGNALS_CARD_REWRITE_ROUNDS', 2),

    'verify' => [
        'max_search_calls' => (int) env('SIGNALS_VERIFY_MAX_SEARCH_CALLS', 24),
        'max_page_requests' => (int) env('SIGNALS_VERIFY_MAX_PAGE_REQUESTS', 60),
        'max_ai_requests' => (int) env('SIGNALS_VERIFY_MAX_AI_REQUESTS', 6),
        'ai_failover_attempts' => (int) env('SIGNALS_VERIFY_AI_FAILOVER_ATTEMPTS', 2),
    ],

    // The curated source inventory (config/signals_sources.php) used as SEARCH targets. Selecting a source never fetches it and never verifies it.
    'sources' => [
        // Verified sources READ DIRECTLY per run (their feed or announcement listing, newest items only). A source is read only after
        // `signals:verify-sources` recorded that it can be; nothing else is fetched. Items already read on an earlier run are skipped. 0 = off.
        'direct_sources_per_run' => (int) env('SIGNALS_DIRECT_SOURCES_PER_RUN', 6),
        'direct_items_per_source' => (int) env('SIGNALS_DIRECT_ITEMS_PER_SOURCE', 3),
        // Registry sources searched per run (a domain-restricted search each, so it needs a provider that honours include_domains). 0 = off.
        'registry_queries' => (int) env('SIGNALS_REGISTRY_QUERIES', 2),
        // Sector-wide searches for inventory rows that have no address yet. 0 = off.
        'registry_category_queries' => (int) env('SIGNALS_REGISTRY_CATEGORY_QUERIES', 0),
        'registry_days' => (int) env('SIGNALS_REGISTRY_DAYS', 45),
        'excluded_methods' => ['directory', 'job_search'],
    ],

    'card' => [
        // Section assignment (SectionAssigner). CONTEXT items name a company but no buyer
        // (a competitor move, a market-level event) and are never scored into the other two.
        'sections' => [
            'act_now_min_score' => (int) env('SIGNALS_ACT_NOW_MIN_SCORE', 22),   // with CONFIRMED or INFERENCE evidence
            'watching_min_score' => (int) env('SIGNALS_WATCHING_MIN_SCORE', 15), // below this a non-hypothesis item is not surfaced
            'act_now_evidence' => ['confirmed', 'inference'],
        ],

        // Evidence derivation (EvidenceGrader).
        'evidence' => [
            // Sources whose host ends with one of these are primary for the organisation they
            // govern or issue for. A company's own domain is primary for that company (checked
            // in code against the buyer's website / name).
            'primary_host_suffixes' => ['.gov.in', '.nic.in', '.gov', '.edu', '.ac.in', '.edu.in', '.gov.uk', '.europa.eu'],
            // Independent domains that must report the same fact before a non-primary source can
            // support INFERENCE.
            'corroboration_domains' => 2,
        ],

        // Sell lines that say nothing. Matched on the normalised line; a line is also rejected
        // when, after removing these terms and filler words, fewer than `min_specific_words` remain.
        'sell_line' => [
            'min_specific_words' => 3,
            'vague_terms' => [
                'ai', 'artificial intelligence', 'ai solution', 'ai solutions', 'ai platform', 'digital transformation',
                'our platform', 'our solution', 'our solutions', 'our product', 'our products', 'our offering', 'platform',
                'solution', 'solutions', 'product', 'products', 'technology', 'software', 'services', 'service',
                'innovation', 'transformation', 'automation', 'analytics', 'cloud', 'erp', 'hrms', 'lms', 'saas',
                'end to end', 'end-to-end', 'next generation', 'cutting edge', 'state of the art', 'world class',
                'comprehensive', 'integrated', 'scalable', 'robust', 'seamless', 'holistic', 'enterprise',
            ],
            'filler_words' => ['a', 'an', 'the', 'of', 'for', 'to', 'and', 'or', 'with', 'in', 'on', 'our', 'your', 'their', 'its', 'we', 'can', 'could', 'offer', 'provide', 'sell', 'pitch', 'propose', 'deliver', 'implement', 'deploy'],
        ],

        // Plain-English rules for the face of the card (PlainLanguageRules, enforced by the gate on
        // researched leads). The face is: what happened, what it means for us, what to do.
        'plain' => [
            'max_sentence_words' => (int) env('SIGNALS_CARD_MAX_SENTENCE_WORDS', 20),
            'so_what_min_sentences' => 2,
            'so_what_min_words' => 8,
            'max_sentences' => ['headline' => 1, 'what_happened' => 3, 'likely_problem' => 3, 'soft_marketing_angle' => 3],
            // Whole words / phrases that must not appear on the face. They may appear in the
            // collapsed detail. ("confirmed" is allowed in prose: it is only banned as a chip.)
            'banned_terms' => [
                'entry point', 'inference', 'inferred', 'hypothesis', 'qualification', 'qualified lead', 'signal', 'signals',
                'evidence level', 'pipeline', 'scoring', 'score', 'buying trigger', 'enum',
            ],
        ],

        // Urgency band stored in `urgency`: act_this_week | act_this_month | nurture.
        'urgency' => [
            'this_week_days' => 7,
            'this_month_days' => 30,
            'this_week_min_score' => 5,   // score_urgency
            'this_month_min_score' => 3,
        ],

        // entry_point = 'other' needs a stated reason; if more than this share of recent
        // items land there the entry-point list is wrong and should be revisited.
        'entry_point_other_max_share' => (float) env('SIGNALS_ENTRY_OTHER_MAX_SHARE', 0.10),
    ],

    // Deciding on a signal (slice 2, Docs/agentic-crm/slices/S02-signals-front-door.md). Each decision is kept in g2g_signal_reviews, never overwritten.
    'review' => [
        // Why a person dismissed a signal. Required to dismiss on the Signal Review screen; the original screen's buttons send none (stored as `other`).
        // Chosen by the assistant on 2026-11-03 at the owner's request, from the researcher's own rejection codes (RunAccounting::LABELS), the region
        // scope and the competitor feed section. `no_budget` is left out on purpose: a buyer's budget is learned in conversation, after contact, so it is a
        // lead outcome, not a reason a public signal can be judged on. Editing this list needs no migration; history stores the code, not the label.
        'reasons' => [
            'not_a_buyer' => 'Not a buyer for our products',
            'already_customer' => 'Already our customer',
            'wrong_product' => 'Real signal, wrong product',
            'stale' => 'Too old to act on',
            'duplicate' => 'Duplicate of another signal',
            'source_unreliable' => 'The source is unreliable',
            'out_of_region' => 'Outside our region',
            'competitor_in_place' => 'A competitor is already in place',
            'other' => 'Other (a note is required)',
        ],
        'note_max' => 1000,
        // What the original screen's "Not relevant" button is stored as, since it sends no reason.
        'legacy_dismiss_reason' => 'other',
        'legacy_note' => 'Decided on the original screen.',
    ],
];
