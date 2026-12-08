<?php

declare(strict_types=1);

namespace App\Config;

/**
 * Typed Platform Settings Registry & Validator.
 *
 * Reconciles historical system_settings.group_name drift while enforcing strict
 * types, ranges, allowed enums, compatibility invariants, and secret/env boundaries.
 */
class SystemSettingsRegistry
{
    public const APPROVED_EMBEDDING_MODEL = 'nomic-embed-text';
    public const APPROVED_VECTOR_DIMENSION = 768;
    public const APPROVED_FALLBACK_CHAT_MODELS = ['qwen3:0.6b', 'qwen3:1.7b'];

    /**
     * Infrastructure-only environment variables that can NEVER be overridden via DB/API.
     *
     * @var array<string, array<string, mixed>>
     */
    private const INFRASTRUCTURE_KEYS = [
        'APP_ENV' => ['group' => 'infrastructure', 'type' => 'string', 'secret' => false, 'consumer' => 'Config / Runtime Environment'],
        'APP_DEBUG' => ['group' => 'infrastructure', 'type' => 'bool', 'secret' => false, 'consumer' => 'Config / Error Diagnostics'],
        'APP_URL' => ['group' => 'infrastructure', 'type' => 'url', 'secret' => false, 'consumer' => 'Config / BillingConfig'],
        'APP_ENCRYPTION_KEY' => ['group' => 'infrastructure', 'type' => 'secret', 'secret' => true, 'consumer' => 'CryptoService (AES-256-GCM)'],
        'APP_KEY' => ['group' => 'infrastructure', 'type' => 'secret', 'secret' => true, 'consumer' => 'Optional Preview Token Signing'],
        'TRUSTED_PROXIES' => ['group' => 'infrastructure', 'type' => 'string', 'secret' => false, 'consumer' => 'RateLimiter Proxy Resolution'],
        'DB_HOST' => ['group' => 'infrastructure', 'type' => 'string', 'secret' => false, 'consumer' => 'Database'],
        'DB_PORT' => ['group' => 'infrastructure', 'type' => 'int', 'secret' => false, 'consumer' => 'Database'],
        'DB_DATABASE' => ['group' => 'infrastructure', 'type' => 'string', 'secret' => false, 'consumer' => 'Database'],
        'DB_USERNAME' => ['group' => 'infrastructure', 'type' => 'string', 'secret' => true, 'consumer' => 'Database'],
        'DB_PASSWORD' => ['group' => 'infrastructure', 'type' => 'secret', 'secret' => true, 'consumer' => 'Database'],
        'OLLAMA_HOST' => ['group' => 'infrastructure', 'type' => 'string', 'secret' => false, 'consumer' => 'OllamaService / EmbeddingService'],
        'OLLAMA_PORT' => ['group' => 'infrastructure', 'type' => 'int', 'secret' => false, 'consumer' => 'OllamaService / EmbeddingService'],
        'QDRANT_HOST' => ['group' => 'infrastructure', 'type' => 'string', 'secret' => false, 'consumer' => 'QdrantService'],
        'QDRANT_PORT' => ['group' => 'infrastructure', 'type' => 'int', 'secret' => false, 'consumer' => 'QdrantService'],
        'REDIS_HOST' => ['group' => 'infrastructure', 'type' => 'string', 'secret' => false, 'consumer' => 'RedisService'],
        'REDIS_PORT' => ['group' => 'infrastructure', 'type' => 'int', 'secret' => false, 'consumer' => 'RedisService'],
        'REDIS_USERNAME' => ['group' => 'infrastructure', 'type' => 'string', 'secret' => false, 'consumer' => 'RedisService'],
        'REDIS_PASSWORD' => ['group' => 'infrastructure', 'type' => 'string', 'secret' => true, 'consumer' => 'RedisService'],
        'REDIS_DB' => ['group' => 'infrastructure', 'type' => 'int', 'secret' => false, 'consumer' => 'RedisService'],
        'REDIS_TLS' => ['group' => 'infrastructure', 'type' => 'bool', 'secret' => false, 'consumer' => 'RedisService'],
        'REDIS_TIMEOUT' => ['group' => 'infrastructure', 'type' => 'string', 'secret' => false, 'consumer' => 'RedisService'],
        'REDIS_RETRY_ATTEMPTS' => ['group' => 'infrastructure', 'type' => 'int', 'secret' => false, 'consumer' => 'RedisService'],
        'MAIL_ENABLED' => ['group' => 'infrastructure', 'type' => 'bool', 'secret' => false, 'consumer' => 'MailService Delivery Kill Switch'],
        'MAIL_VERIFICATION_REQUIRED' => ['group' => 'infrastructure', 'type' => 'bool', 'secret' => false, 'consumer' => 'Auth Signup & Login'],
        'PAYMENT_GATEWAY_ENABLED' => ['group' => 'infrastructure', 'type' => 'bool', 'secret' => false, 'consumer' => 'BillingConfig Kill Switch'],
        'PAYMENT_GATEWAY_MODE' => ['group' => 'infrastructure', 'type' => 'string', 'secret' => false, 'consumer' => 'BillingConfig Test/Live Guard'],
    ];

    /**
     * Authoritative definition of platform-managed system_settings keys.
     *
     * @var array<string, array<string, mixed>>
     */
    private const DEFINITIONS = [
        // ---------------------------------------------------------------------
        // 1. General & Branding
        // ---------------------------------------------------------------------
        'platform_name' => [
            'group' => 'general',
            'legacy_groups' => ['general'],
            'type' => 'string',
            'default' => 'Monk IT X Platform',
            'min_len' => 2,
            'max_len' => 120,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'Admin / Invoice / Metadata',
            'implemented' => true,
        ],
        'platform_tagline' => [
            'group' => 'general',
            'legacy_groups' => ['general'],
            'type' => 'string',
            'default' => 'Enterprise Sovereign AI Chatbot & Agentic Infrastructure',
            'min_len' => 0,
            'max_len' => 255,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'Platform Metadata / Invoice',
            'implemented' => true,
        ],
        'support_email' => [
            'group' => 'general',
            'legacy_groups' => ['general'],
            'type' => 'email',
            'default' => 'support@monkitx.com',
            'allow_empty' => true,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'Platform Support / Invoices',
            'implemented' => true,
        ],
        'contact_phone' => [
            'group' => 'general',
            'legacy_groups' => ['general'],
            'type' => 'string',
            'default' => '',
            'max_len' => 40,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'Platform Metadata',
            'implemented' => true,
        ],
        'platform_website' => [
            'group' => 'general',
            'legacy_groups' => ['general'],
            'type' => 'url',
            'default' => '',
            'allow_empty' => true,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'Platform Metadata',
            'implemented' => true,
        ],
        'company_address' => [
            'group' => 'general',
            'legacy_groups' => ['general'],
            'type' => 'string',
            'default' => '',
            'max_len' => 500,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'BillingService Invoice Metadata',
            'implemented' => true,
        ],
        'company_logo' => [
            'group' => 'general',
            'legacy_groups' => ['general'],
            'type' => 'url',
            'default' => '',
            'allow_empty' => true,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'RuntimeThemeService & GlobalRuntimeRenderer',
            'implemented' => true,
        ],
        'brand_primary_color' => [
            'group' => 'branding',
            'legacy_groups' => ['branding', 'general'],
            'type' => 'hex_color',
            'default' => '#5B3DF5',
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'RuntimeThemeService & GlobalRuntimeRenderer',
            'implemented' => true,
        ],
        'brand_secondary_color' => [
            'group' => 'branding',
            'legacy_groups' => ['branding', 'general'],
            'type' => 'hex_color',
            'default' => '#A78BFA',
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'RuntimeThemeService & GlobalRuntimeRenderer',
            'implemented' => true,
        ],
        'brand_accent_color' => [
            'group' => 'branding',
            'legacy_groups' => ['branding', 'general'],
            'type' => 'hex_color',
            'default' => '#EC4899',
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'RuntimeThemeService & GlobalRuntimeRenderer',
            'implemented' => true,
        ],
        'platform_favicon' => [
            'group' => 'branding',
            'legacy_groups' => ['branding', 'general'],
            'type' => 'url',
            'default' => '',
            'allow_empty' => true,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'RuntimeThemeService & GlobalRuntimeRenderer',
            'implemented' => true,
        ],

        // ---------------------------------------------------------------------
        // 2. Defaults & Preferences
        // ---------------------------------------------------------------------
        'default_timezone' => [
            'group' => 'defaults',
            'legacy_groups' => ['preferences', 'defaults'],
            'type' => 'timezone',
            'default' => 'Asia/Kolkata',
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'Platform & Onboarding Defaults',
            'implemented' => true,
        ],
        'default_date_format' => [
            'group' => 'defaults',
            'legacy_groups' => ['preferences', 'defaults'],
            'type' => 'enum',
            'default' => 'MMMM DD, YYYY',
            'allowed' => ['YYYY-MM-DD', 'DD/MM/YYYY', 'MM/DD/YYYY', 'MMMM DD, YYYY'],
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'Platform & Formatting Defaults',
            'implemented' => true,
        ],
        'default_currency' => [
            'group' => 'defaults',
            'legacy_groups' => ['preferences', 'defaults'],
            'type' => 'enum',
            'default' => 'INR',
            'allowed' => ['INR', 'USD', 'EUR', 'GBP'],
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'Platform Display Currency',
            'implemented' => true,
        ],
        'default_language' => [
            'group' => 'defaults',
            'legacy_groups' => ['preferences', 'defaults'],
            'type' => 'string',
            'default' => 'en',
            'min_len' => 2,
            'max_len' => 20,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'Default Bot / Workspace Language',
            'implemented' => true,
        ],
        'default_dashboard_view' => [
            'group' => 'defaults',
            'legacy_groups' => ['preferences', 'defaults'],
            'type' => 'string',
            'default' => 'dashboard',
            'max_len' => 50,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'Frontend Navigation Default (Step 3 UI)',
            'implemented' => false,
        ],
        'default_ai_agent' => [
            'group' => 'defaults',
            'legacy_groups' => ['preferences', 'defaults'],
            'type' => 'string',
            'default' => 'customer_support',
            'max_len' => 60,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'Default Onboarding Role Template',
            'implemented' => false,
        ],
        'auto_provision_bot' => [
            'group' => 'defaults',
            'legacy_groups' => ['general', 'defaults', 'tenants'],
            'type' => 'bool',
            'default' => true,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'Signup Bot Auto-Provisioning Policy',
            'implemented' => true,
        ],

        // ---------------------------------------------------------------------
        // 3. Tenants & Onboarding Policy
        // ---------------------------------------------------------------------
        'default_free_messages_quota' => [
            'group' => 'tenants',
            'legacy_groups' => ['defaults', 'tenants'],
            'type' => 'int',
            'default' => 200,
            'min' => 10,
            'max' => 1000000,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => false,
            'consumer' => 'Plan Quota Reference (plans table authoritative)',
            'implemented' => false,
        ],
        'default_free_docs_quota' => [
            'group' => 'tenants',
            'legacy_groups' => ['defaults', 'tenants'],
            'type' => 'int',
            'default' => 2,
            'min' => 1,
            'max' => 1000,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => false,
            'consumer' => 'Plan Quota Reference (plans table authoritative)',
            'implemented' => false,
        ],
        'default_storage_mb' => [
            'group' => 'tenants',
            'legacy_groups' => ['tenants', 'defaults'],
            'type' => 'int',
            'default' => 1,
            'min' => 1,
            'max' => 102400,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => false,
            'consumer' => 'Plan Storage Reference (plans table authoritative)',
            'implemented' => false,
        ],
        'allowed_origins_wildcard' => [
            'group' => 'tenants',
            'legacy_groups' => ['security', 'tenants'],
            'type' => 'bool',
            'default' => false,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'WidgetSecurity / Domain Policy (strict deny by default)',
            'implemented' => true,
        ],
        'allow_self_serve_signup' => [
            'group' => 'tenants',
            'legacy_groups' => ['tenants'],
            'type' => 'bool',
            'default' => true,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'public/api/auth/signup.php',
            'implemented' => true,
        ],
        'require_email_verify' => [
            'group' => 'tenants',
            'legacy_groups' => ['tenants'],
            'type' => 'bool',
            'default' => true,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'public/api/auth/signup.php & login.php',
            'implemented' => true,
        ],

        // ---------------------------------------------------------------------
        // 4. AI Models & Generation Parameters
        // ---------------------------------------------------------------------
        'default_llm_model' => [
            'group' => 'aimodels',
            'legacy_groups' => ['defaults', 'aimodels'],
            'type' => 'string',
            'default' => 'qwen3:0.6b',
            'min_len' => 2,
            'max_len' => 100,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'OllamaService / chat.php / chat-stream.php',
            'implemented' => true,
        ],
        'default_embedding_model' => [
            'group' => 'aimodels',
            'legacy_groups' => ['defaults', 'aimodels'],
            'type' => 'enum',
            'default' => self::APPROVED_EMBEDDING_MODEL,
            'allowed' => [self::APPROVED_EMBEDDING_MODEL, self::APPROVED_EMBEDDING_MODEL . ':latest'],
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => false,
            'consumer' => 'EmbeddingService (locked to 768-dim compatibility)',
            'implemented' => true,
        ],
        'vector_dimension' => [
            'group' => 'aimodels',
            'legacy_groups' => ['aimodels'],
            'type' => 'int',
            'default' => self::APPROVED_VECTOR_DIMENSION,
            'min' => self::APPROVED_VECTOR_DIMENSION,
            'max' => self::APPROVED_VECTOR_DIMENSION,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => false,
            'consumer' => 'QdrantService / EmbeddingService',
            'implemented' => true,
        ],
        'llm_temperature' => [
            'group' => 'aimodels',
            'legacy_groups' => ['aimodels'],
            'type' => 'float',
            'default' => 0.4,
            'min' => 0.0,
            'max' => 2.0,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'OllamaService',
            'implemented' => true,
        ],
        'llm_top_p' => [
            'group' => 'aimodels',
            'legacy_groups' => ['aimodels'],
            'type' => 'float',
            'default' => 0.9,
            'min' => 0.05,
            'max' => 1.0,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'OllamaService',
            'implemented' => true,
        ],
        'llm_max_tokens' => [
            'group' => 'aimodels',
            'legacy_groups' => ['aimodels'],
            'type' => 'int',
            'default' => 350,
            'min' => 32,
            'max' => 4096,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'OllamaService (num_predict cap)',
            'implemented' => true,
        ],
        'llm_context_window' => [
            'group' => 'aimodels',
            'legacy_groups' => ['aimodels'],
            'type' => 'int',
            'default' => 2048,
            'min' => 512,
            'max' => 32768,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'OllamaService (num_ctx cap)',
            'implemented' => true,
        ],

        // ---------------------------------------------------------------------
        // 5. RAG & Document Ingestion Runtime Settings (also bridged with advanced)
        // ---------------------------------------------------------------------
        'vector_similarity_threshold' => [
            'group' => 'advanced',
            'legacy_groups' => ['advanced', 'aimodels'],
            'type' => 'float',
            'default' => 0.35,
            'min' => 0.0,
            'max' => 1.0,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'RAGService / chat-stream.php',
            'implemented' => true,
        ],
        'rag_top_k' => [
            'group' => 'advanced',
            'legacy_groups' => ['advanced', 'aimodels'],
            'type' => 'int',
            'default' => 6,
            'min' => 1,
            'max' => 20,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'RAGService / chat-stream.php',
            'implemented' => true,
        ],
        'rag_max_context_chars' => [
            'group' => 'advanced',
            'legacy_groups' => ['advanced', 'aimodels'],
            'type' => 'int',
            'default' => 3200,
            'min' => 200,
            'max' => 12000,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'RAGService / chat-stream.php',
            'implemented' => true,
        ],
        'rag_chunk_size' => [
            'group' => 'advanced',
            'legacy_groups' => ['advanced', 'aimodels'],
            'type' => 'int',
            'default' => 1000,
            'min' => 200,
            'max' => 4000,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'DocumentIngestionService / TextChunker (future jobs)',
            'implemented' => true,
        ],
        'kb_only_mode' => [
            'group' => 'advanced',
            'legacy_groups' => ['advanced', 'aimodels'],
            'type' => 'bool',
            'default' => true,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'chat-stream.php / chat.php (global default for Knowledge-Base-Only Mode)',
            'implemented' => true,
        ],
        'rag_hybrid_enabled' => [
            'group' => 'advanced',
            'legacy_groups' => ['advanced', 'aimodels'],
            'type' => 'bool',
            'default' => true,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'RAGService (hybrid semantic + lexical search)',
            'implemented' => true,
        ],
        'rag_cache_ttl_seconds' => [
            'group' => 'advanced',
            'legacy_groups' => ['advanced', 'aimodels'],
            'type' => 'int',
            'default' => 60,
            'min' => 0,
            'max' => 3600,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'RAGService (retrieval result cache TTL)',
            'implemented' => true,
        ],
        'rag_chunk_overlap' => [
            'group' => 'advanced',
            'legacy_groups' => ['advanced', 'aimodels'],
            'type' => 'int',
            'default' => 150,
            'min' => 0,
            'max' => 1000,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'DocumentIngestionService / TextChunker (future jobs)',
            'implemented' => true,
        ],
        'kb_only_mode' => [
            'group' => 'advanced',
            'legacy_groups' => ['advanced', 'aimodels'],
            'type' => 'bool',
            'default' => true,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'chat-stream.php / chat.php (global default for Knowledge-Base-Only Mode)',
            'implemented' => true,
        ],
        'rag_hybrid_enabled' => [
            'group' => 'advanced',
            'legacy_groups' => ['advanced', 'aimodels'],
            'type' => 'bool',
            'default' => true,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'RAGService (hybrid semantic + lexical search)',
            'implemented' => true,
        ],
        'rag_cache_ttl_seconds' => [
            'group' => 'advanced',
            'legacy_groups' => ['advanced', 'aimodels'],
            'type' => 'int',
            'default' => 60,
            'min' => 0,
            'max' => 3600,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'RAGService (retrieval result cache TTL)',
            'implemented' => true,
        ],

        // ---------------------------------------------------------------------
        // 6. Billing & Razorpay Provider Config
        // ---------------------------------------------------------------------
        'razorpay_credentials_source' => [
            'group' => 'billing',
            'legacy_groups' => ['billing'],
            'type' => 'enum',
            'default' => 'env',
            'allowed' => ['env', 'db'],
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'BillingConfig Provider Source Selector',
            'implemented' => true,
        ],
        'razorpay_env' => [
            'group' => 'billing',
            'legacy_groups' => ['general', 'billing'],
            'type' => 'enum',
            'default' => 'test',
            'allowed' => ['test', 'live'],
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'BillingConfig Mode Metadata (env safeguard preserved)',
            'implemented' => true,
        ],
        'razorpay_key_id' => [
            'group' => 'billing',
            'legacy_groups' => ['billing'],
            'type' => 'string',
            'default' => '',
            'max_len' => 120,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'BillingConfig (used when source=db)',
            'implemented' => true,
        ],
        'razorpay_key_secret' => [
            'group' => 'billing',
            'legacy_groups' => ['billing'],
            'type' => 'secret',
            'default' => '',
            'max_len' => 512,
            'secret' => true,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'BillingConfig Encrypted Secret (used when source=db)',
            'implemented' => true,
        ],
        'razorpay_webhook_secret' => [
            'group' => 'billing',
            'legacy_groups' => ['billing'],
            'type' => 'secret',
            'default' => '',
            'max_len' => 512,
            'secret' => true,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'BillingConfig Encrypted Secret (used when source=db)',
            'implemented' => true,
        ],
        'billing_currency' => [
            'group' => 'billing',
            'legacy_groups' => ['billing'],
            'type' => 'enum',
            'default' => 'INR',
            'allowed' => ['INR', 'USD', 'EUR', 'GBP'],
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'BillingConfig::getCurrency()',
            'implemented' => true,
        ],
        'billing_tax_rate' => [
            'group' => 'billing',
            'legacy_groups' => ['billing'],
            'type' => 'float',
            'default' => 18.0,
            'min' => 0.0,
            'max' => 100.0,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => false,
            'consumer' => 'Display/Reference Only (plans.gst_rate_percent authoritative)',
            'implemented' => false,
        ],
        'invoice_prefix' => [
            'group' => 'billing',
            'legacy_groups' => ['billing'],
            'type' => 'string',
            'default' => 'INV-',
            'min_len' => 2,
            'max_len' => 20,
            'pattern' => '/^[A-Za-z0-9_-]+$/',
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'BillingService Invoice Number Generator',
            'implemented' => true,
        ],
        'billing_legal_name' => [
            'group' => 'billing',
            'legacy_groups' => ['billing'],
            'type' => 'string',
            'default' => 'Monk IT X Technologies',
            'max_len' => 160,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'BillingService::getInvoiceDetails() / invoice.php',
            'implemented' => true,
        ],
        'billing_address' => [
            'group' => 'billing',
            'legacy_groups' => ['billing'],
            'type' => 'string',
            'default' => '',
            'max_len' => 500,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'BillingService::getInvoiceDetails() / invoice.php',
            'implemented' => true,
        ],

        // ---------------------------------------------------------------------
        // 7. Integrations & Webhooks
        // ---------------------------------------------------------------------
        'webhook_connect_timeout' => [
            'group' => 'integrations',
            'legacy_groups' => ['integrations'],
            'type' => 'int',
            'default' => 3,
            'min' => 1,
            'max' => 30,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'WebhookService CURLOPT_CONNECTTIMEOUT',
            'implemented' => true,
        ],
        'webhook_timeout' => [
            'group' => 'integrations',
            'legacy_groups' => ['integrations'],
            'type' => 'int',
            'default' => 5,
            'min' => 1,
            'max' => 60,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'WebhookService CURLOPT_TIMEOUT',
            'implemented' => true,
        ],
        'webhook_retries' => [
            'group' => 'integrations',
            'legacy_groups' => ['integrations'],
            'type' => 'int',
            'default' => 3,
            'min' => 0,
            'max' => 10,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'WebhookService Retry Ceiling',
            'implemented' => true,
        ],
        'webhook_backoff_base_seconds' => [
            'group' => 'integrations',
            'legacy_groups' => ['integrations'],
            'type' => 'int',
            'default' => 60,
            'min' => 5,
            'max' => 600,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'WebhookService Exponential Backoff Base',
            'implemented' => true,
        ],
        'webhook_max_retry_delay' => [
            'group' => 'integrations',
            'legacy_groups' => ['integrations'],
            'type' => 'int',
            'default' => 3600,
            'min' => 60,
            'max' => 86400,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'WebhookService Max Backoff Delay',
            'implemented' => true,
        ],
        'webhook_retention_days' => [
            'group' => 'integrations',
            'legacy_groups' => ['integrations', 'retention'],
            'type' => 'int',
            'default' => 30,
            'min' => 1,
            'max' => 3650,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => false,
            'consumer' => 'SystemSettingsService::pruneRetention()',
            'implemented' => true,
        ],
        'slack_webhook_url' => [
            'group' => 'integrations',
            'legacy_groups' => ['integrations'],
            'type' => 'secret',
            'default' => '',
            'max_len' => 512,
            'secret' => true,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => false,
            'consumer' => 'Future Platform Slack Dispatcher (Not Yet Implemented)',
            'implemented' => false,
        ],
        'whatsapp_phone_id' => [
            'group' => 'integrations',
            'legacy_groups' => ['integrations'],
            'type' => 'string',
            'default' => '',
            'max_len' => 80,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => false,
            'consumer' => 'Platform Fallback Metadata (per-org channel_integrations primary)',
            'implemented' => false,
        ],
        'widget_cdn_url' => [
            'group' => 'integrations',
            'legacy_groups' => ['integrations'],
            'type' => 'url',
            'default' => '',
            'allow_empty' => true,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => false,
            'consumer' => 'Widget Snippet Generator (Step 3 UI)',
            'implemented' => false,
        ],

        // ---------------------------------------------------------------------
        // 8. Notifications & SMTP Configuration
        // ---------------------------------------------------------------------
        'smtp_credentials_source' => [
            'group' => 'notifications',
            'legacy_groups' => ['notifications'],
            'type' => 'enum',
            'default' => 'env',
            'allowed' => ['env', 'db'],
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'MailService Provider Source Selector',
            'implemented' => true,
        ],
        'smtp_host' => [
            'group' => 'notifications',
            'legacy_groups' => ['notifications'],
            'type' => 'string',
            'default' => '',
            'max_len' => 255,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'MailService (used when source=db)',
            'implemented' => true,
        ],
        'smtp_port' => [
            'group' => 'notifications',
            'legacy_groups' => ['notifications'],
            'type' => 'int',
            'default' => 587,
            'min' => 1,
            'max' => 65535,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'MailService (used when source=db)',
            'implemented' => true,
        ],
        'smtp_username' => [
            'group' => 'notifications',
            'legacy_groups' => ['notifications'],
            'type' => 'string',
            'default' => '',
            'max_len' => 255,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'MailService (used when source=db)',
            'implemented' => true,
        ],
        'smtp_password' => [
            'group' => 'notifications',
            'legacy_groups' => ['notifications'],
            'type' => 'secret',
            'default' => '',
            'max_len' => 512,
            'secret' => true,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'MailService Encrypted Secret (used when source=db)',
            'implemented' => true,
        ],
        'smtp_encryption' => [
            'group' => 'notifications',
            'legacy_groups' => ['notifications'],
            'type' => 'enum',
            'default' => 'tls',
            'allowed' => ['tls', 'ssl', 'none'],
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'MailService (used when source=db)',
            'implemented' => true,
        ],
        'smtp_from_email' => [
            'group' => 'notifications',
            'legacy_groups' => ['notifications'],
            'type' => 'email',
            'default' => '',
            'allow_empty' => true,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'MailService (used when source=db)',
            'implemented' => true,
        ],
        'smtp_from_name' => [
            'group' => 'notifications',
            'legacy_groups' => ['notifications'],
            'type' => 'string',
            'default' => 'Monk IT X',
            'max_len' => 120,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'MailService (used when source=db)',
            'implemented' => true,
        ],
        'alert_tenant_signup' => [
            'group' => 'notifications',
            'legacy_groups' => ['notifications'],
            'type' => 'bool',
            'default' => true,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => false,
            'consumer' => 'Future Admin Alert Dispatcher (Not Yet Implemented)',
            'implemented' => false,
        ],
        'alert_quota_exhausted' => [
            'group' => 'notifications',
            'legacy_groups' => ['notifications'],
            'type' => 'bool',
            'default' => true,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => false,
            'consumer' => 'Future Quota Alert Dispatcher (Not Yet Implemented)',
            'implemented' => false,
        ],

        // ---------------------------------------------------------------------
        // 9. Security & Auth Limits
        // ---------------------------------------------------------------------
        'session_timeout_minutes' => [
            'group' => 'security',
            'legacy_groups' => ['security'],
            'type' => 'int',
            'default' => 1440,
            'min' => 5,
            'max' => 43200,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'AdminAuth Inactivity Timeout',
            'implemented' => true,
        ],
        'enforce_2fa_for_admins' => [
            'group' => 'security',
            'legacy_groups' => ['security'],
            'type' => 'bool',
            'default' => false,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => false,
            'consumer' => 'Future Admin 2FA Enforcement (Not Yet Implemented)',
            'implemented' => false,
        ],
        'max_failed_logins' => [
            'group' => 'security',
            'legacy_groups' => ['security'],
            'type' => 'int',
            'default' => 5,
            'min' => 3,
            'max' => 20,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'auth/login.php, admin/auth/login.php, admin-login.php',
            'implemented' => true,
        ],
        'lockout_minutes' => [
            'group' => 'security',
            'legacy_groups' => ['security'],
            'type' => 'int',
            'default' => 5,
            'min' => 1,
            'max' => 1440,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'auth/login.php, admin/auth/login.php, admin-login.php',
            'implemented' => true,
        ],

        // ---------------------------------------------------------------------
        // 10. Advanced Rate Limits, Streaming & Logging
        // ---------------------------------------------------------------------
        'debug_log_level' => [
            'group' => 'advanced',
            'legacy_groups' => ['advanced'],
            'type' => 'enum',
            'default' => 'info',
            'allowed' => ['debug', 'info', 'warning', 'error', 'critical'],
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'Logger::log()',
            'implemented' => true,
        ],
        'sse_timeout_seconds' => [
            'group' => 'advanced',
            'legacy_groups' => ['advanced'],
            'type' => 'int',
            'default' => 180,
            'min' => 30,
            'max' => 300,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'chat-stream.php / OllamaService',
            'implemented' => true,
        ],
        'max_concurrent_streams' => [
            'group' => 'advanced',
            'legacy_groups' => ['general', 'advanced'],
            'type' => 'int',
            'default' => 10,
            'min' => 1,
            'max' => 100,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'chat-stream.php Concurrent Slot Guard',
            'implemented' => true,
        ],
        'max_upload_size_mb' => [
            'group' => 'advanced',
            'legacy_groups' => ['advanced'],
            'type' => 'int',
            'default' => 10,
            'min' => 1,
            'max' => 100,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'knowledge/upload.php',
            'implemented' => true,
        ],
        'rate_limit_rpm' => [
            'group' => 'advanced',
            'legacy_groups' => ['advanced'],
            'type' => 'int',
            'default' => 60,
            'min' => 5,
            'max' => 6000,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'Global API / Baseline Chat Rate Ceiling',
            'implemented' => true,
        ],
        'rate_limit_chat_rpm' => [
            'group' => 'advanced',
            'legacy_groups' => ['advanced'],
            'type' => 'int',
            'default' => 30,
            'min' => 5,
            'max' => 1000,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'chat.php & chat-stream.php',
            'implemented' => true,
        ],
        'rate_limit_presence_rpm' => [
            'group' => 'advanced',
            'legacy_groups' => ['advanced'],
            'type' => 'int',
            'default' => 120,
            'min' => 10,
            'max' => 3000,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'widget/presence.php',
            'implemented' => true,
        ],
        'rate_limit_api_rpm' => [
            'group' => 'advanced',
            'legacy_groups' => ['advanced'],
            'type' => 'int',
            'default' => 120,
            'min' => 10,
            'max' => 6000,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'v1/me.php & v1/contacts.php',
            'implemented' => true,
        ],
        'rate_limit_upload_per_5m' => [
            'group' => 'advanced',
            'legacy_groups' => ['advanced'],
            'type' => 'int',
            'default' => 20,
            'min' => 2,
            'max' => 500,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'knowledge/upload.php',
            'implemented' => true,
        ],
        'rate_limit_signup_per_5m' => [
            'group' => 'advanced',
            'legacy_groups' => ['advanced', 'tenants'],
            'type' => 'int',
            'default' => 10,
            'min' => 2,
            'max' => 200,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'auth/signup.php',
            'implemented' => true,
        ],

        // ---------------------------------------------------------------------
        // 11. Maintenance Mode
        // ---------------------------------------------------------------------
        'system_status' => [
            'group' => 'maintenance',
            'legacy_groups' => ['general', 'maintenance'],
            'type' => 'enum',
            'default' => 'operational',
            'allowed' => ['operational', 'maintenance'],
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'MaintenanceGuard (SaaSAuth, Chat, Widget, Forms, V1, Index)',
            'implemented' => true,
        ],
        'maintenance_message' => [
            'group' => 'maintenance',
            'legacy_groups' => ['maintenance'],
            'type' => 'string',
            'default' => 'We are currently performing scheduled maintenance. Please check back shortly.',
            'max_len' => 500,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'MaintenanceGuard HTTP 503 Response',
            'implemented' => true,
        ],
        'maintenance_retry_after' => [
            'group' => 'maintenance',
            'legacy_groups' => ['maintenance'],
            'type' => 'int',
            'default' => 300,
            'min' => 30,
            'max' => 86400,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'MaintenanceGuard Retry-After Header',
            'implemented' => true,
        ],

        // ---------------------------------------------------------------------
        // 12. Retention & Privacy
        // ---------------------------------------------------------------------
        'data_retention_days' => [
            'group' => 'retention',
            'legacy_groups' => ['retention'],
            'type' => 'int',
            'default' => 365,
            'min' => 7,
            'max' => 3650,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => false,
            'consumer' => 'SystemSettingsService::pruneRetention() / bin/backup.php',
            'implemented' => true,
        ],
        'audit_retention_days' => [
            'group' => 'retention',
            'legacy_groups' => ['retention'],
            'type' => 'int',
            'default' => 365,
            'min' => 30,
            'max' => 3650,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => false,
            'consumer' => 'Audit Retention Policy (protected minimum 30d)',
            'implemented' => true,
        ],
        'log_raw_prompts' => [
            'group' => 'retention',
            'legacy_groups' => ['retention'],
            'type' => 'bool',
            'default' => true,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'Logger / Chat Diagnostic Logging Policy',
            'implemented' => true,
        ],
        'mask_pii_telemetry' => [
            'group' => 'retention',
            'legacy_groups' => ['retention'],
            'type' => 'bool',
            'default' => true,
            'secret' => false,
            'env_only' => false,
            'editable' => true,
            'restart_required' => false,
            'immediate' => true,
            'consumer' => 'Logger Telemetry Redaction',
            'implemented' => true,
        ],
    ];

    /**
     * All platform-managed registry entries.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        return self::DEFINITIONS;
    }

    /**
     * Infrastructure env-only keys descriptor.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function infrastructureKeys(): array
    {
        return self::INFRASTRUCTURE_KEYS;
    }

    public static function isInfrastructureKey(string $key): bool
    {
        return isset(self::INFRASTRUCTURE_KEYS[$key]) || isset(self::INFRASTRUCTURE_KEYS[strtoupper($key)]);
    }

    public static function has(string $key): bool
    {
        return isset(self::DEFINITIONS[$key]);
    }

    public static function getDefinition(string $key): ?array
    {
        return self::DEFINITIONS[$key] ?? null;
    }

    public static function isSecret(string $key): bool
    {
        return !empty(self::DEFINITIONS[$key]['secret']);
    }

    public static function canonicalGroup(string $key, string $fallback = 'general'): string
    {
        return (string) (self::DEFINITIONS[$key]['group'] ?? $fallback);
    }

    /**
     * Keys belonging to a canonical group (or matching a historical legacy group alias).
     *
     * @return array<int, string>
     */
    public static function keysForGroup(string $group): array
    {
        $g = strtolower(trim($group));
        $keys = [];
        foreach (self::DEFINITIONS as $key => $def) {
            if (($def['group'] ?? '') === $g || in_array($g, $def['legacy_groups'] ?? [], true)) {
                $keys[] = $key;
            }
        }
        return $keys;
    }

    /**
     * Strict cast for runtime read paths without mutating DB.
     */
    public static function castValue(string $key, mixed $raw): mixed
    {
        $def = self::DEFINITIONS[$key] ?? null;
        if ($def === null) {
            return $raw;
        }

        $default = $def['default'] ?? null;
        if ($raw === null || $raw === '') {
            return $default;
        }

        switch ($def['type']) {
            case 'bool':
                if (is_bool($raw)) {
                    return $raw;
                }
                $s = strtolower(trim((string) $raw));
                if (in_array($s, ['1', 'true', 'yes', 'on'], true)) {
                    return true;
                }
                if (in_array($s, ['0', 'false', 'no', 'off'], true)) {
                    return false;
                }
                return (bool) $default;

            case 'int':
                if (!is_numeric($raw)) {
                    return (int) $default;
                }
                $val = (int) $raw;
                if (isset($def['min']) && $val < (int) $def['min']) {
                    return (int) $default;
                }
                if (isset($def['max']) && $val > (int) $def['max']) {
                    return (int) $default;
                }
                return $val;

            case 'float':
                if (!is_numeric($raw)) {
                    return (float) $default;
                }
                $val = (float) $raw;
                if (isset($def['min']) && $val < (float) $def['min']) {
                    return (float) $default;
                }
                if (isset($def['max']) && $val > (float) $def['max']) {
                    return (float) $default;
                }
                return $val;

            case 'enum':
                $str = trim((string) $raw);
                foreach ($def['allowed'] ?? [] as $opt) {
                    if (strcasecmp($str, (string) $opt) === 0) {
                        return (string) $opt;
                    }
                }
                return $default;

            default:
                return trim((string) $raw);
        }
    }

    /**
     * Validate and normalize an incoming administrative setting value.
     *
     * @param array<string, mixed> $context
     * @return array{valid:bool, normalized:mixed, storage:string, error:?string}
     */
    public static function normalizeAndValidate(string $key, mixed $value, array $context = []): array
    {
        if (self::isInfrastructureKey($key)) {
            return [
                'valid' => false,
                'normalized' => null,
                'storage' => '',
                'error' => "Setting '{$key}' is environment-managed and cannot be modified via API.",
            ];
        }

        $def = self::DEFINITIONS[$key] ?? null;
        if ($def === null) {
            return [
                'valid' => false,
                'normalized' => null,
                'storage' => '',
                'error' => "Unknown or unsupported setting key '{$key}'.",
            ];
        }

        if (empty($def['editable'])) {
            return [
                'valid' => false,
                'normalized' => null,
                'storage' => '',
                'error' => "Setting '{$key}' is read-only.",
            ];
        }

        if (is_array($value) || is_object($value)) {
            return [
                'valid' => false,
                'normalized' => null,
                'storage' => '',
                'error' => "Setting '{$key}' must be a scalar value.",
            ];
        }

        $type = (string) $def['type'];

        // Allow empty string on optional string/url/email/secret/empty-cleared numeric? No: numeric requires valid number!
        if ($type === 'bool') {
            if (is_bool($value)) {
                $boolVal = $value;
            } else {
                $str = strtolower(trim((string) $value));
                if (in_array($str, ['1', 'true', 'yes', 'on'], true)) {
                    $boolVal = true;
                } elseif (in_array($str, ['0', 'false', 'no', 'off'], true)) {
                    $boolVal = false;
                } else {
                    return ['valid' => false, 'normalized' => null, 'storage' => '', 'error' => "Setting '{$key}' must be a valid boolean."];
                }
            }
            return [
                'valid' => true,
                'normalized' => $boolVal,
                'storage' => $boolVal ? 'true' : 'false',
                'error' => null,
            ];
        }

        if ($type === 'int') {
            $rawStr = trim((string) $value);
            if ($rawStr === '' || filter_var($rawStr, FILTER_VALIDATE_INT) === false) {
                return ['valid' => false, 'normalized' => null, 'storage' => '', 'error' => "Setting '{$key}' must be a whole integer."];
            }
            $intVal = (int) $rawStr;
            if (isset($def['min']) && $intVal < (int) $def['min']) {
                return ['valid' => false, 'normalized' => null, 'storage' => '', 'error' => "Setting '{$key}' must be at least {$def['min']}."];
            }
            if (isset($def['max']) && $intVal > (int) $def['max']) {
                return ['valid' => false, 'normalized' => null, 'storage' => '', 'error' => "Setting '{$key}' must not exceed {$def['max']}."];
            }
            return [
                'valid' => true,
                'normalized' => $intVal,
                'storage' => (string) $intVal,
                'error' => null,
            ];
        }

        if ($type === 'float') {
            $rawStr = trim((string) $value);
            if ($rawStr === '' || !is_numeric($rawStr)) {
                return ['valid' => false, 'normalized' => null, 'storage' => '', 'error' => "Setting '{$key}' must be numeric."];
            }
            $floatVal = (float) $rawStr;
            if (isset($def['min']) && $floatVal < (float) $def['min']) {
                return ['valid' => false, 'normalized' => null, 'storage' => '', 'error' => "Setting '{$key}' must be >= {$def['min']}."];
            }
            if (isset($def['max']) && $floatVal > (float) $def['max']) {
                return ['valid' => false, 'normalized' => null, 'storage' => '', 'error' => "Setting '{$key}' must be <= {$def['max']}."];
            }
            return [
                'valid' => true,
                'normalized' => $floatVal,
                'storage' => (string) $floatVal,
                'error' => null,
            ];
        }

        $strVal = trim((string) $value);

        if ($type === 'enum') {
            foreach ($def['allowed'] ?? [] as $allowed) {
                if (strcasecmp($strVal, (string) $allowed) === 0) {
                    return [
                        'valid' => true,
                        'normalized' => (string) $allowed,
                        'storage' => (string) $allowed,
                        'error' => null,
                    ];
                }
            }
            $opts = implode(', ', $def['allowed'] ?? []);
            return ['valid' => false, 'normalized' => null, 'storage' => '', 'error' => "Setting '{$key}' must be one of: {$opts}."];
        }

        if ($type === 'email') {
            if ($strVal === '' && !empty($def['allow_empty'])) {
                return ['valid' => true, 'normalized' => '', 'storage' => '', 'error' => null];
            }
            if (!filter_var($strVal, FILTER_VALIDATE_EMAIL)) {
                return ['valid' => false, 'normalized' => null, 'storage' => '', 'error' => "Setting '{$key}' must be a valid email address."];
            }
            return ['valid' => true, 'normalized' => $strVal, 'storage' => $strVal, 'error' => null];
        }

        if ($type === 'url') {
            if ($strVal === '' && !empty($def['allow_empty'])) {
                return ['valid' => true, 'normalized' => '', 'storage' => '', 'error' => null];
            }
            if (!filter_var($strVal, FILTER_VALIDATE_URL)) {
                return ['valid' => false, 'normalized' => null, 'storage' => '', 'error' => "Setting '{$key}' must be a valid URL."];
            }
            $scheme = strtolower((string) parse_url($strVal, PHP_URL_SCHEME));
            if (!in_array($scheme, ['http', 'https'], true)) {
                return ['valid' => false, 'normalized' => null, 'storage' => '', 'error' => "Setting '{$key}' must use http or https protocol."];
            }
            return ['valid' => true, 'normalized' => $strVal, 'storage' => $strVal, 'error' => null];
        }

        if ($type === 'hex_color') {
            if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $strVal)) {
                return ['valid' => false, 'normalized' => null, 'storage' => '', 'error' => "Setting '{$key}' must be a valid 6-digit hex color (e.g. #5B3DF5)."];
            }
            return ['valid' => true, 'normalized' => strtoupper($strVal), 'storage' => strtoupper($strVal), 'error' => null];
        }

        if ($type === 'timezone') {
            if (!in_array($strVal, \DateTimeZone::listIdentifiers(), true)) {
                return ['valid' => false, 'normalized' => null, 'storage' => '', 'error' => "Setting '{$key}' must be a valid IANA timezone identifier."];
            }
            return ['valid' => true, 'normalized' => $strVal, 'storage' => $strVal, 'error' => null];
        }

        if ($type === 'secret') {
            $maxLen = (int) ($def['max_len'] ?? 512);
            if (mb_strlen($strVal) > $maxLen) {
                return ['valid' => false, 'normalized' => null, 'storage' => '', 'error' => "Setting '{$key}' exceeds maximum length ({$maxLen})."];
            }
            return ['valid' => true, 'normalized' => $strVal, 'storage' => $strVal, 'error' => null];
        }

        // Generic validated string
        $minLen = (int) ($def['min_len'] ?? 0);
        $maxLen = (int) ($def['max_len'] ?? 1000);
        if (mb_strlen($strVal) < $minLen) {
            return ['valid' => false, 'normalized' => null, 'storage' => '', 'error' => "Setting '{$key}' must be at least {$minLen} characters."];
        }
        if (mb_strlen($strVal) > $maxLen) {
            return ['valid' => false, 'normalized' => null, 'storage' => '', 'error' => "Setting '{$key}' must not exceed {$maxLen} characters."];
        }
        if (!empty($def['pattern']) && $strVal !== '' && !preg_match($def['pattern'], $strVal)) {
            return ['valid' => false, 'normalized' => null, 'storage' => '', 'error' => "Setting '{$key}' contains invalid characters."];
        }

        return ['valid' => true, 'normalized' => $strVal, 'storage' => $strVal, 'error' => null];
    }
}
