<?php

/*
|--------------------------------------------------------------------------
| AI & Intelligence — G2G
|--------------------------------------------------------------------------
|
| The configuration behind the centralised AI & Intelligence console. It is the
| G2G half of the arrangement LMS K-12 already runs: the same capability names,
| the same provider/model/credential resolution, the same route prefix — reading
| G2G's own database rather than the school ERP's.
|
| WHY THIS FILE EXISTS RATHER THAN MORE ENV VARS
|
| G2G had two provider keys in config (config/gemini.php, config/deepseek.php),
| each read directly by one caller, and nothing that could answer "which provider
| is this organisation actually calling, with whose key". That question is what
| AI Providers, Model Management and Usage & Cost are all views over, so the
| answer has to live in one place the runtime and the screens both read.
|
| Nothing here replaces config/gemini.php or config/deepseek.php. Those keep
| working exactly as they did; this block adds the *resolvable* layer above them,
| and `AiConfigurationResolver` falls back to these env values so an organisation
| with no saved credential behaves precisely as it does today.
|
*/

return [
    /*
    | Where the shared intelligence API is mounted. Matches LMS K-12's
    | `config('ai.route_prefix')` so a caller written against one product's
    | endpoint reaches the same path on the other.
    */
    'route_prefix' => env('AI_ROUTE_PREFIX', 'api/ai'),

    /*
    |--------------------------------------------------------------------------
    | Model providers
    |--------------------------------------------------------------------------
    |
    | `driver` is what an unconfigured AI module resolves to. It is deliberately
    | the last step of the precedence in `AiConfigurationResolver`, not the first:
    | a credential saved against a module wins over it, and this is only the
    | answer when nobody has said anything more specific.
    |
    | `api_type` is the value a provider's credentials are tagged with in
    | `ai_api_keys.api_type`. It exists because credential rows written at
    | different times used different conventions, and one lookup has to resolve
    | both. Rows written by the AI Providers screen use the provider key itself.
    |
    */
    'provider' => [
        'driver' => env('AI_PROVIDER', 'gemini'),

        'gemini' => [
            // Read from config/gemini.php's own env var, so a deployment that has
            // already set GEMINI_API_KEY keeps working with no .env change.
            'api_key' => env('GEMINI_API_KEY'),
            // No version segment: the REST shape is /models/{model}:generateContent.
            'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
            'model' => env('GEMINI_MODEL', 'gemini-3.6-flash'),
            'timeout' => (int) env('GEMINI_REQUEST_TIMEOUT', 45),
            'max_output_tokens' => (int) env('GEMINI_MAX_OUTPUT_TOKENS', 2048),
            'api_type' => env('GEMINI_API_TYPE', 'gemini'),
            // Additional platform credentials for automatic failover, on top of
            // GEMINI_API_KEY: a comma-separated GEMINI_API_KEYS and/or GEMINI_API_KEY_1
            // .. GEMINI_API_KEY_20. Only used when no key is saved in `ai_api_keys`.
            'extra_api_keys' => array_values(array_filter(array_merge(
                explode(',', (string) env('GEMINI_API_KEYS', '')),
                array_map(fn ($n) => env("GEMINI_API_KEY_{$n}"), range(1, 20))
            ), fn ($key) => is_string($key) && trim($key) !== '')),
        ],

        'openrouter' => [
            'api_key' => env('OPENROUTER_API_KEY'),
            'base_url' => env('OPENROUTER_BASE_URL', 'https://openrouter.ai/api/v1'),
            'model' => env('OPENROUTER_MODEL', 'deepseek/deepseek-chat'),
            'timeout' => (int) env('OPENROUTER_TIMEOUT', 45),
            'max_output_tokens' => (int) env('OPENROUTER_MAX_OUTPUT_TOKENS', 2048),
            'api_type' => env('OPENROUTER_API_TYPE', 'OPENROUTER_API_KEY'),
        ],

        'deepseek' => [
            'api_key' => env('DEEPSEEK_API_KEY'),
            'base_url' => env('DEEPSEEK_BASE_URL', 'https://api.deepseek.com/v1'),
            'model' => env('DEEPSEEK_MODEL', 'deepseek-chat'),
            'timeout' => (int) env('DEEPSEEK_TIMEOUT_SECONDS', 600),
            'max_output_tokens' => (int) env('DEEPSEEK_MAX_OUTPUT_TOKENS', 0),
            'api_type' => env('DEEPSEEK_API_TYPE', 'DEEPSEEK_API_KEY'),
            // Send `thinking: disabled` for deepseek-flash / deepseek-v4-* so JSON answers are not
            // swallowed by reasoning tokens. See AiModelClient::callOpenAiCompatible().
            'disable_thinking' => filter_var(env('DEEPSEEK_DISABLE_THINKING', true), FILTER_VALIDATE_BOOLEAN),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Money
    |--------------------------------------------------------------------------
    |
    | The currencies a model's price (`ai_models.currency`) may be quoted in, as
    | code => symbol. The default is rupees: the developer company and the
    | organisations that use this platform both pay in INR, and a vendor's dollar
    | price is entered as USD rather than converted behind the user's back. Adding
    | a currency here is all it takes for the API, the command and the screens to
    | accept it. The rupee sign is written as an escape so the file stays ASCII.
    */
    'currencies' => [
        'INR' => "\u{20B9}",
        'USD' => '$',
    ],

    'default_currency' => 'INR',

    /*
    |--------------------------------------------------------------------------
    | Credential failover
    |--------------------------------------------------------------------------
    |
    | When an organisation has several credentials for one provider, a quota /
    | rate-limit / invalid-key failure moves the request to the next healthy one.
    | Health (cooldowns) lives in the cache. Each credential is tried at most once
    | per request, bounded by `max_attempts`.
    */
    'failover' => [
        // Modules whose credentials are reserved for them: rows bound to these modules are
        // never picked up by another module's shared-pool fallback. Default: Signals.
        'exclusive_modules' => array_values(array_filter(array_map('trim', explode(',', (string) env('AI_EXCLUSIVE_MODULES', env('SIGNALS_AI_MODULE', 'signals')))))),
        'providers' => array_values(array_filter(array_map('trim', explode(',', (string) env('AI_FAILOVER_PROVIDERS', 'gemini'))))),
        'max_attempts' => (int) env('AI_FAILOVER_MAX_ATTEMPTS', 20),
        // Provider 5xx (e.g. 503 overloaded): also move to the next key, each tried once.
        // Still bounded by max_attempts; lower this to stop sooner during a provider outage.
        'max_transient_attempts' => (int) env('AI_FAILOVER_MAX_TRANSIENT_ATTEMPTS', 20),
        // 429 with no Retry-After / retryDelay from the provider.
        'quota_cooldown_seconds' => (int) env('AI_FAILOVER_QUOTA_COOLDOWN', 60),
        // Bounds applied to a provider-supplied retry delay.
        'min_cooldown_seconds' => (int) env('AI_FAILOVER_MIN_COOLDOWN', 5),
        'max_cooldown_seconds' => (int) env('AI_FAILOVER_MAX_COOLDOWN', 3600),
        'transient_cooldown_seconds' => (int) env('AI_FAILOVER_TRANSIENT_COOLDOWN', 15),
        // Rejected/revoked key: retried later in case it was fixed, not disabled in the DB.
        'invalid_cooldown_seconds' => (int) env('AI_FAILOVER_INVALID_COOLDOWN', 3600),
    ],

    'rate_limit' => [
        'per_minute' => (int) env('AI_RATE_LIMIT_PER_MINUTE', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Chat lifecycle and chat actions
    |--------------------------------------------------------------------------
    |
    | lifecycle.enabled     route /ask through the twelve-stage lifecycle (trace, evidence,
    |                       proposed actions, reports). Off = the original four-step pipeline.
    | chat_actions.require_approval
    |                       a write proposed from the chat also needs an administrator's approval.
    |                       Keep in step with the frontend's NEXT_PUBLIC_CHAT_ACTION_APPROVALS.
    */
    'lifecycle' => [
        'enabled' => (bool) env('AI_LIFECYCLE_ENABLED', false),
    ],

    'chat_actions' => [
        'require_approval' => (bool) env('AI_CHAT_ACTION_APPROVALS', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Shared AI engine: which product this deployment serves
    |--------------------------------------------------------------------------
    | The same engine as LMS K-12 (see app/Domain/AI/Core). `product` is this deployment's product key; `packs` is the
    | list of products the engine can serve (key => ProductPack class); `isolate_products` (default off) makes the
    | registry and executor show and run only this product's agents. Off changes nothing that already works.
    */
    // Which model the agent builders (requirement router, LMS course agent) ask: gemini (default) or deepseek.
    'agent_builder_provider' => env('G2G_AGENT_AI', 'gemini'),
    // When the chosen provider is out of quota/balance or down, try the other one (Gemini <-> DeepSeek).
    'agent_builder_failover' => (bool) env('G2G_AGENT_FAILOVER', true),
    'agent_builder_model' => env('G2G_AGENT_MODEL', 'gemini-3.1-flash-lite'),
    // Gemini models to fall back to, in order, when the one above is used up (the free allowance is per model).
    'agent_builder_models' => env('G2G_AGENT_MODELS', 'gemini-3.5-flash-lite,gemini-flash-lite-latest,gemini-flash-latest'),
    // The model for the field assistant (the sparkle beside a form field). Lite, because a thinking model returned 0 tokens.
    // The "Generative AI" box (field assistant, Create tab, /ai/generate) answers on this provider and model, whatever the
    // module's other AI features use. `deepseek-flash` is DeepSeek V4.1 Flash, the id DeepSeek's /models lists
    // (`deepseek-v4-flash` is only routed to it). An empty provider goes back to the Models screen's choice.
    'generative_ai' => [
        'provider' => env('AI_GENERATIVE_PROVIDER', 'deepseek'),
        'model' => env('AI_GENERATIVE_MODEL', 'deepseek-flash'),
    ],

    'field_edit_model' => env('G2G_FIELD_EDIT_MODEL', 'gemini-3.1-flash-lite'),

    // Measured, approved improvement of agents (App\Domain\AI\Improvement). Records are files; no migration.
    'improvement' => [
        'directory' => storage_path('app/ai/improvement'),
        // Products this installation serves. Each keeps its own agents, cases and versions.
        'products' => ['people_competency', 'enterprise_brain', 'higher_education'],
        'targets' => [
            \App\Services\Ai\Improvement\IntentRouterTarget::class,
            \App\Services\Ai\Improvement\UnderstandingTarget::class,
            \App\Services\Ai\Improvement\CourseIntentTarget::class,
            \App\Services\Ai\Improvement\TaskReviewTarget::class,
            \App\Services\Ai\Improvement\GapAssessmentTarget::class,
            \App\Services\Ai\Improvement\AnswerCheckTarget::class,
        ],
        // Run the loop by itself every night (test, suggest, test). It never approves. Off until switched on.
        'auto' => (bool) env('AI_IMPROVEMENT_AUTO', false),
    ],

    // The universal agent (App\Domain\AI\Agent): what tools each product offers it.
    'agent' => [
        // 'universal': the task screen runs on the shared engine. 'classic': the older G2G task agent.
        'task_engine' => env('AI_TASK_ENGINE', 'universal'),
        // The data.change tool (a few records, after a yes, never money, marks or accounts).
        'direct_changes' => (bool) env('AI_AGENT_DIRECT_CHANGES', true),
        'providers' => [
            'default' => [
                \App\Services\Ai\Agent\G2gToolProvider::class,
                \App\Domain\AI\Agent\KnowledgeToolProvider::class,
            ],
        ],
    ],

    'orchestration' => [
        'product' => env('AI_ORCHESTRATION_PRODUCT', 'people_competency'),
        'isolate_products' => (bool) env('AI_ORCHESTRATION_ISOLATE_PRODUCTS', true),
        'packs' => [
            'people_competency' => \App\Services\Lms\Content\G2gProductPack::class,
        ],
        // Names a caller may use for a product, mapped to the product key agents carry.
        'product_aliases' => ['g2g' => 'people_competency'],
        // Where generated automations are kept (one JSON file each). Defaults to storage/app/ai/g2g_automations.
        'automation_path' => env('AI_AUTOMATION_PATH', null),
        // Extra agent providers (see AgentProvider). G2G's own are built into the registry.
        'agent_providers' => [],
        // Which class runs an agent, by the agent's `source`.
        'agent_runners' => [
            'gtm_agent' => \App\Domain\AI\Orchestration\G2gAgentRunner::class,
            'agent_gateway' => \App\Domain\AI\Orchestration\G2gAgentRunner::class,
            'crm_agent' => \App\Domain\AI\Orchestration\G2gAgentRunner::class,
            'content_engine' => \App\Domain\AI\Orchestration\G2gAgentRunner::class,
            'assessment_engine' => \App\Domain\AI\Orchestration\G2gAgentRunner::class,
            'course_builder' => \App\Domain\AI\Orchestration\G2gAgentRunner::class,
            'course_team' => \App\Domain\AI\Orchestration\G2gAgentRunner::class,
            'course_autopilot' => \App\Domain\AI\Orchestration\G2gAgentRunner::class,
            'generated_automation' => \App\Domain\AI\Orchestration\G2gAgentRunner::class,
            'qa_tester' => \App\Domain\AI\Orchestration\G2gAgentRunner::class,
            'agentic_tool' => \App\Domain\AI\Orchestration\G2gAgentRunner::class,
            'agentic_catalogue' => \App\Domain\AI\Orchestration\G2gAgentRunner::class,
        ],
    ],
];
