<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\Database;
use App\Services\SubscriptionEntitlementService;
use App\Services\WebScraperService;
use Exception;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/DocumentIngestionService.php';
require_once __DIR__ . '/QdrantService.php';
require_once __DIR__ . '/WebScraperService.php';

class OnboardingService
{
    /**
     * Enforce that the organization has an operational subscription or active Free Trial
     * before allowing access to onboarding routes/APIs.
     */
    public static function enforceOnboardingAccess(PDO $pdo, int $organizationId): void
    {
        $sub = SubscriptionEntitlementService::getSubscription($pdo, $organizationId);
        if (!SubscriptionEntitlementService::isSubscriptionOperational($sub)) {
            if (!headers_sent()) {
                http_response_code(403);
                header('Content-Type: application/json; charset=utf-8');
            }
            echo json_encode([
                'success' => false,
                'code' => 'SUBSCRIPTION_REQUIRED',
                'error' => 'An active subscription or 72-hour Free Trial is required to access workspace onboarding.',
                'redirect' => '/pricing/?action=trial'
            ]);
            exit;
        }
    }

    /**
     * Get or initialize current onboarding state for an organization
     */
    public static function getState(PDO $pdo, int $organizationId): array
    {
        // 1. Fetch organization details
        $orgStmt = $pdo->prepare('SELECT id, name, slug, status, onboarding_completed FROM organizations WHERE id = :org_id LIMIT 1');
        $orgStmt->execute([':org_id' => $organizationId]);
        $org = $orgStmt->fetch(PDO::FETCH_ASSOC);

        if (!$org) {
            throw new RuntimeException('Organization not found.');
        }

        // Optional fallback settings
        $settingsStmt = $pdo->prepare('SELECT support_email, website FROM organization_settings WHERE organization_id = :org_id LIMIT 1');
        $settingsStmt->execute([':org_id' => $organizationId]);
        $orgSettings = $settingsStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        // 2. Fetch or create organization_onboarding record
        $stmt = $pdo->prepare('SELECT * FROM organization_onboarding WHERE organization_id = :org_id LIMIT 1');
        $stmt->execute([':org_id' => $organizationId]);
        $onboarding = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$onboarding) {
            // Check for existing default bot created earlier if any
            $botStmt = $pdo->prepare('SELECT id, name, system_prompt, welcome_message, type, language, model FROM bots WHERE organization_id = :org_id ORDER BY id ASC LIMIT 1');
            $botStmt->execute([':org_id' => $organizationId]);
            $defaultBot = $botStmt->fetch(PDO::FETCH_ASSOC);

            $defaultAgentId = $defaultBot ? (int) $defaultBot['id'] : null;
            $defaultAgentName = $defaultBot ? $defaultBot['name'] : ($org['name'] . ' AI Assistant');
            $defaultPrompt = $defaultBot ? $defaultBot['system_prompt'] : null;
            $defaultWorkType = $defaultBot && !empty($defaultBot['type']) ? $defaultBot['type'] : 'Customer Support';

            $insertStmt = $pdo->prepare('
                INSERT INTO organization_onboarding (
                    organization_id, current_step, is_completed,
                    business_name, business_type, business_website, support_email, business_language,
                    agent_id, agent_name, agent_work_type, system_prompt,
                    created_at, updated_at
                ) VALUES (
                    :org_id, 1, :is_completed,
                    :b_name, "ecommerce", :b_web, :b_email, "English",
                    :agent_id, :agent_name, :work_type, :prompt,
                    NOW(), NOW()
                )
            ');

            $isCompleted = (int) ($org['onboarding_completed'] ?? 0);
            $insertStmt->execute([
                ':org_id' => $organizationId,
                ':is_completed' => $isCompleted,
                ':b_name' => $org['name'],
                ':b_web' => !empty($orgSettings['website']) ? $orgSettings['website'] : null,
                ':b_email' => !empty($orgSettings['support_email']) ? $orgSettings['support_email'] : null,
                ':agent_id' => $defaultAgentId,
                ':agent_name' => $defaultAgentName,
                ':work_type' => $defaultWorkType,
                ':prompt' => $defaultPrompt
            ]);

            $stmt->execute([':org_id' => $organizationId]);
            $onboarding = $stmt->fetch(PDO::FETCH_ASSOC);
        }

        $botId = !empty($onboarding['agent_id']) ? (int) $onboarding['agent_id'] : null;
        $botRow = null;

        if ($botId) {
            $botStmt = $pdo->prepare('SELECT id, name, system_prompt, welcome_message, type, language, model FROM bots WHERE id = :bot_id AND organization_id = :org_id LIMIT 1');
            $botStmt->execute([':bot_id' => $botId, ':org_id' => $organizationId]);
            $botRow = $botStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            if (!$botRow) {
                $botId = null;
            }
        }

        // If bot_id is missing, find or assign existing org bot
        if (!$botId) {
            $botStmt = $pdo->prepare('SELECT id, name, system_prompt, welcome_message, type, language, model FROM bots WHERE organization_id = :org_id ORDER BY id ASC LIMIT 1');
            $botStmt->execute([':org_id' => $organizationId]);
            $foundBot = $botStmt->fetch(PDO::FETCH_ASSOC);
            if ($foundBot) {
                $botId = (int) $foundBot['id'];
                $botRow = $foundBot;
                $updateBotStmt = $pdo->prepare('UPDATE organization_onboarding SET agent_id = :bot_id, agent_name = :name WHERE organization_id = :org_id');
                $updateBotStmt->execute([
                    ':bot_id' => $botId,
                    ':name' => $foundBot['name'],
                    ':org_id' => $organizationId
                ]);
                $onboarding['agent_id'] = $botId;
                $onboarding['agent_name'] = $foundBot['name'];
            }
        }

        // 3. Fetch active public API key for the agent
        $apiKey = null;
        if ($botId) {
            $keyStmt = $pdo->prepare('SELECT public_key FROM api_keys WHERE bot_id = :bot_id AND status = "active" ORDER BY id DESC LIMIT 1');
            $keyStmt->execute([':bot_id' => $botId]);
            $keyRow = $keyStmt->fetch(PDO::FETCH_ASSOC);
            if ($keyRow) {
                $apiKey = $keyRow['public_key'];
            } else {
                $newKey = 'pk_live_' . bin2hex(random_bytes(24));
                $insertKey = $pdo->prepare('INSERT INTO api_keys (bot_id, public_key, status, created_at) VALUES (:bot_id, :key, "active", NOW())');
                $insertKey->execute([':bot_id' => $botId, ':key' => $newKey]);
                $apiKey = $newKey;
            }
        }

        // 4. Fetch Knowledge Sources for the agent
        $knowledgeSources = [];
        $indexedCount = 0;
        $failedCount = 0;
        if ($botId) {
            $docStmt = $pdo->prepare('
                SELECT id, name, file_type, status, error_message, created_at
                FROM documents
                WHERE bot_id = :bot_id
                ORDER BY id DESC
            ');
            $docStmt->execute([':bot_id' => $botId]);
            $knowledgeSources = $docStmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($knowledgeSources as $src) {
                $st = strtoupper((string) ($src['status'] ?? ''));
                if ($st === 'INDEXED') {
                    $indexedCount++;
                } elseif ($st === 'FAILED') {
                    $failedCount++;
                }
            }
        }

        // 5. Host and Widget script snippet (public key only)
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost:8080';
        $scheme = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') ? 'https' : 'http';
        $baseUrl = "{$scheme}://{$host}";
        $embedSnippet = $apiKey
            ? "<!-- Monk IT X AI Chatbot Widget -->\n<script src=\"{$baseUrl}/widget.js\" data-key=\"{$apiKey}\"></script>"
            : '';

        $businessLanguage = !empty($onboarding['business_language']) ? (string) $onboarding['business_language'] : 'English';
        $businessWebsite = !empty($onboarding['business_website'])
            ? (string) $onboarding['business_website']
            : (!empty($orgSettings['website']) ? (string) $orgSettings['website'] : '');
        $supportEmail = !empty($onboarding['support_email'])
            ? (string) $onboarding['support_email']
            : (!empty($orgSettings['support_email']) ? (string) $orgSettings['support_email'] : '');

        return [
            'organization_id' => $organizationId,
            'business_name' => $onboarding['business_name'] ?: $org['name'],
            'business_type' => $onboarding['business_type'] ?: 'ecommerce',
            'business_type_custom' => $onboarding['business_type_custom'] ?: '',
            'business_website' => $businessWebsite,
            'business_description' => $onboarding['business_description'] ?: '',
            'business_language' => $businessLanguage,
            'support_email' => $supportEmail,
            'current_step' => (int) $onboarding['current_step'],
            'is_completed' => (bool) $onboarding['is_completed'],
            'completed_at' => $onboarding['completed_at'],
            'agent' => [
                'id' => $botId,
                'name' => ($botRow['name'] ?? null) ?: ($onboarding['agent_name'] ?: ($org['name'] . ' AI Assistant')),
                'work_type' => ($botRow['type'] ?? null) ?: ($onboarding['agent_work_type'] ?: 'Customer Support'),
                'system_prompt' => ($botRow['system_prompt'] ?? null) ?: ($onboarding['system_prompt'] ?: ''),
                'welcome_message' => ($botRow['welcome_message'] ?? null) ?: 'Hi there! How can I help you today?',
                'language' => ($botRow['language'] ?? null) ?: $businessLanguage,
                'model' => ($botRow['model'] ?? null) ?: 'qwen3:0.6b',
                'api_key' => $apiKey
            ],
            'knowledge_sources' => $knowledgeSources,
            'knowledge_count' => count($knowledgeSources),
            'indexed_knowledge_count' => $indexedCount,
            'failed_knowledge_count' => $failedCount,
            'website' => [
                'url' => $onboarding['website_url'] ?: '',
                'connected' => (bool) $onboarding['website_connected'],
                'skipped' => (bool) $onboarding['website_skipped'],
                'embed_snippet' => $embedSnippet,
                'script_url' => "{$baseUrl}/widget.js"
            ]
        ];
    }

    /**
     * Save Step 1: Business Details
     */
    public static function saveStep1(
        PDO $pdo,
        int $organizationId,
        string $businessName,
        string $businessType,
        ?string $customType = null,
        ?string $businessWebsite = null,
        ?string $businessDescription = null,
        ?string $businessLanguage = null,
        ?string $supportEmail = null
    ): array {
        $businessName = trim($businessName);
        if (mb_strlen($businessName) < 2) {
            throw new InvalidArgumentException('Business name must be at least 2 characters.');
        }
        if (mb_strlen($businessName) > 180) {
            throw new InvalidArgumentException('Business name must not exceed 180 characters.');
        }

        $businessType = strtolower(trim($businessType));
        $validTypes = ['ecommerce', 'education', 'real_estate', 'saas', 'other'];
        if (!in_array($businessType, $validTypes, true)) {
            $businessType = 'other';
        }

        $customType = $customType !== null ? trim($customType) : '';
        if ($businessType === 'other' && mb_strlen($customType) < 2) {
            throw new InvalidArgumentException('Please specify your custom business type.');
        }

        $businessWebsite = $businessWebsite !== null ? trim($businessWebsite) : '';
        if ($businessWebsite !== '') {
            if (!preg_match('#^https?://#i', $businessWebsite)) {
                throw new InvalidArgumentException('Business website URL must start with http:// or https://');
            }
            if (!filter_var($businessWebsite, FILTER_VALIDATE_URL)) {
                throw new InvalidArgumentException('Please enter a valid business website URL.');
            }
        }

        $supportEmail = $supportEmail !== null ? trim($supportEmail) : '';
        if ($supportEmail !== '' && !filter_var($supportEmail, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Please enter a valid business contact email address.');
        }

        $businessLanguage = $businessLanguage !== null ? trim($businessLanguage) : 'English';
        if ($businessLanguage === '') {
            $businessLanguage = 'English';
        }
        $businessLanguage = mb_substr($businessLanguage, 0, 50);

        $businessDescription = $businessDescription !== null ? trim($businessDescription) : '';
        if (mb_strlen($businessDescription) > 2000) {
            throw new InvalidArgumentException('Business description must not exceed 2,000 characters.');
        }

        $pdo->beginTransaction();
        try {
            // Update organization name cleanly without creating duplicate org rows
            $updateOrg = $pdo->prepare('UPDATE organizations SET name = :name, updated_at = NOW() WHERE id = :id');
            $updateOrg->execute([':name' => $businessName, ':id' => $organizationId]);

            // Upsert onboarding record
            $stmt = $pdo->prepare('
                INSERT INTO organization_onboarding (
                    organization_id, current_step, business_name, business_type, business_type_custom,
                    business_website, business_description, business_language, support_email, updated_at
                ) VALUES (
                    :org_id, 2, :b_name, :b_type, :b_custom,
                    :b_web, :b_desc, :b_lang, :b_email, NOW()
                ) ON DUPLICATE KEY UPDATE
                    business_name = VALUES(business_name),
                    business_type = VALUES(business_type),
                    business_type_custom = VALUES(business_type_custom),
                    business_website = VALUES(business_website),
                    business_description = VALUES(business_description),
                    business_language = VALUES(business_language),
                    support_email = VALUES(support_email),
                    current_step = GREATEST(current_step, 2),
                    updated_at = NOW()
            ');
            $stmt->execute([
                ':org_id' => $organizationId,
                ':b_name' => $businessName,
                ':b_type' => $businessType,
                ':b_custom' => $businessType === 'other' ? $customType : null,
                ':b_web' => $businessWebsite !== '' ? $businessWebsite : null,
                ':b_desc' => $businessDescription !== '' ? $businessDescription : null,
                ':b_lang' => $businessLanguage,
                ':b_email' => $supportEmail !== '' ? $supportEmail : null
            ]);

            // Sync contact email & website to organization_settings cleanly
            $syncSettings = $pdo->prepare('
                INSERT INTO organization_settings (organization_id, support_email, website, created_at, updated_at)
                VALUES (:org_id, :email, :web, NOW(), NOW())
                ON DUPLICATE KEY UPDATE
                    support_email = COALESCE(VALUES(support_email), support_email),
                    website = COALESCE(VALUES(website), website),
                    updated_at = NOW()
            ');
            $syncSettings->execute([
                ':org_id' => $organizationId,
                ':email' => $supportEmail !== '' ? $supportEmail : null,
                ':web' => $businessWebsite !== '' ? $businessWebsite : null
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return self::getState($pdo, $organizationId);
    }

    /**
     * Generate an appropriate initial system prompt and welcome greeting
     */
    public static function generatePrompt(
        string $businessName,
        string $businessType,
        string $workType,
        ?string $businessDescription = null,
        string $language = 'English'
    ): array {
        $businessName = trim($businessName) ?: 'Our Company';
        $normalizedType = strtolower(trim($businessType));
        $normalizedWork = strtolower(str_replace(['&', '  '], ['and', ' '], trim($workType)));
        $businessDescription = $businessDescription !== null ? trim($businessDescription) : '';
        $language = trim($language) ?: 'English';

        $industryContext = match ($normalizedType) {
            'ecommerce' => "an innovative e-commerce business. Visitors may ask about product features, pricing, availability, orders, returns, and shipping.",
            'education' => "a modern educational institution / academy. Students and parents will inquire about courses, curricula, admissions, certifications, and fee schedules.",
            'real_estate' => "a premier real estate agency. Clients will inquire about property listings, scheduled viewings, locations, mortgage estimates, and consultations.",
            default => "a forward-thinking business in {$businessName}. Visitors will ask questions about our products, services, capabilities, and business solutions."
        };

        $descSection = $businessDescription !== ''
            ? "\nBusiness Overview: {$businessDescription}\n"
            : '';

        if (str_contains($normalizedWork, 'support')) {
            $roleInstructions = "You are a friendly, patient, and knowledgeable Customer Support Specialist. Your goal is to answer inquiries accurately using the knowledge base, troubleshoot common customer challenges, and provide clear next steps. When you don't know the answer, politely invite the visitor to leave their contact details so our team can follow up.";
            $defaultWelcome = "Hello! 👋 Welcome to {$businessName}. How can I assist you with your questions or support needs today?";
        } elseif (str_contains($normalizedWork, 'lead')) {
            $roleInstructions = "You are an engaging Lead Generation & Qualification Assistant. Your objective is to understand the visitor's key requirements, highlight how {$businessName} solves their specific pain points, and collect their name, work email, and phone number to connect them with our specialists.";
            $defaultWelcome = "Hi there! 👋 Welcome to {$businessName}. Are you looking to explore our solutions for your team? Tell me a bit about what you need!";
        } elseif (str_contains($normalizedWork, 'appointment') || str_contains($normalizedWork, 'booking')) {
            $roleInstructions = "You are an efficient Appointment and Booking Assistant. Guide visitors through discovering our services, answering scheduling questions, and collecting their preferred dates, times, and contact information for confirmed consultation calls.";
            $defaultWelcome = "Welcome to {$businessName}! 📅 Would you like to schedule an introductory consultation or learn more about our services?";
        } elseif (str_contains($normalizedWork, 'sales')) {
            $roleInstructions = "You are a proactive Sales Assistant for {$businessName}. Emphasize the core value propositions, recommend matching packages or products based on visitor requirements, address pricing considerations, and encourage visitors to take the next step.";
            $defaultWelcome = "Welcome to {$businessName}! 🚀 Looking to find the right solution for your goals? Let me guide you to the best option!";
        } else {
            $roleInstructions = "You are a professional General Business Assistant representing {$businessName}. Answer general questions about our company, capabilities, working hours, and offerings accurately, while maintaining a warm and helpful tone.";
            $defaultWelcome = "Hello and welcome to {$businessName}! How can I help you today?";
        }

        $languageRule = !PromptBuilder::isEnglishLanguage($language)
            ? "\n4. Respond primarily in {$language} unless the visitor writes in another language."
            : '';

        $systemPrompt = "You are the official AI representative for {$businessName}, {$industryContext}\n{$descSection}\n{$roleInstructions}\n\nCore Operational Guidelines:\n1. Base your answers strictly on the knowledge base and business context provided.\n2. Be concise, polite, and maintain a professional tone.\n3. If a question is outside the scope of your knowledge, do not invent answers; politely say you do not have that information.{$languageRule}";

        return [
            'system_prompt' => $systemPrompt,
            'prompt' => $systemPrompt,
            'welcome_message' => $defaultWelcome
        ];
    }

    /**
     * Save Step 2: Agent Configuration (Concurrency-safe against duplicate creation)
     */
    public static function saveStep2(
        PDO $pdo,
        int $organizationId,
        ?int $userId,
        string $agentName,
        string $workType,
        string $systemPrompt,
        ?string $welcomeMessage = null,
        ?string $language = null,
        ?string $model = null
    ): array {
        $agentName = trim($agentName);
        if (mb_strlen($agentName) < 2) {
            throw new InvalidArgumentException('Agent name must be at least 2 characters.');
        }

        $systemPrompt = trim($systemPrompt);
        if (mb_strlen($systemPrompt) < 10) {
            throw new InvalidArgumentException('System prompt must be at least 10 characters.');
        }

        $workType = trim($workType) ?: 'Customer Support';
        $welcomeMessage = $welcomeMessage !== null ? trim($welcomeMessage) : '';
        if ($welcomeMessage === '') {
            $welcomeMessage = "Hello! 👋 Welcome to our assistant. How can I help you today?";
        }

        $language = $language !== null ? trim($language) : 'English';
        if ($language === '') {
            $language = 'English';
        }
        $language = mb_substr($language, 0, 50);

        $allowedModels = ['qwen3:0.6b', 'qwen3:1.7b'];
        $model = $model !== null ? trim($model) : 'qwen3:0.6b';
        if (!in_array($model, $allowedModels, true)) {
            $model = 'qwen3:0.6b';
        }

        $pdo->beginTransaction();
        try {
            // Lock onboarding row first to prevent duplicate agent creation under concurrent requests
            $onbStmt = $pdo->prepare('SELECT agent_id FROM organization_onboarding WHERE organization_id = :org_id LIMIT 1 FOR UPDATE');
            $onbStmt->execute([':org_id' => $organizationId]);
            $onboarding = $onbStmt->fetch(PDO::FETCH_ASSOC);

            $botId = !empty($onboarding['agent_id']) ? (int) $onboarding['agent_id'] : null;

            // Lock/find existing org bot if onboarding.agent_id is null
            if (!$botId) {
                $findBot = $pdo->prepare('SELECT id FROM bots WHERE organization_id = :org_id ORDER BY id ASC LIMIT 1 FOR UPDATE');
                $findBot->execute([':org_id' => $organizationId]);
                $existingBot = $findBot->fetch(PDO::FETCH_ASSOC);
                if ($existingBot) {
                    $botId = (int) $existingBot['id'];
                }
            }

            if ($botId) {
                // UPDATE existing bot — prevent duplicate creation on reload/concurrency
                $updateBot = $pdo->prepare('
                    UPDATE bots
                    SET name = :name,
                        type = :type,
                        system_prompt = :prompt,
                        welcome_message = :welcome,
                        language = :language,
                        model = :model,
                        status = "active",
                        updated_at = NOW()
                    WHERE id = :id AND organization_id = :org_id
                ');
                $updateBot->execute([
                    ':name' => $agentName,
                    ':type' => $workType,
                    ':prompt' => $systemPrompt,
                    ':welcome' => $welcomeMessage,
                    ':language' => $language,
                    ':model' => $model,
                    ':id' => $botId,
                    ':org_id' => $organizationId
                ]);
            } else {
                // Enforce subscription agent quota before creating new
                SubscriptionEntitlementService::enforceAgentLimit($pdo, $organizationId);

                $slug = preg_replace('/[^a-z0-9]+/', '-', strtolower($agentName));
                $slug = trim($slug, '-') ?: 'agent';
                $slug .= '-' . bin2hex(random_bytes(3));

                $insertBot = $pdo->prepare('
                    INSERT INTO bots (
                        organization_id, user_id, name, type, slug,
                        system_prompt, welcome_message, language, model, status,
                        icon, icon_color, created_at, updated_at
                    ) VALUES (
                        :org_id, :user_id, :name, :type, :slug,
                        :prompt, :welcome, :language, :model, "active",
                        "bot", "indigo", NOW(), NOW()
                    )
                ');
                $insertBot->execute([
                    ':org_id' => $organizationId,
                    ':user_id' => $userId,
                    ':name' => $agentName,
                    ':type' => $workType,
                    ':slug' => $slug,
                    ':prompt' => $systemPrompt,
                    ':welcome' => $welcomeMessage,
                    ':language' => $language,
                    ':model' => $model
                ]);
                $botId = (int) $pdo->lastInsertId();
            }

            // Ensure an active API key exists for this bot
            $keyStmt = $pdo->prepare('SELECT id FROM api_keys WHERE bot_id = :bot_id AND status = "active" LIMIT 1');
            $keyStmt->execute([':bot_id' => $botId]);
            if (!$keyStmt->fetch()) {
                $newKey = 'pk_live_' . bin2hex(random_bytes(24));
                $insertKey = $pdo->prepare('INSERT INTO api_keys (bot_id, public_key, status, created_at) VALUES (:bot_id, :key, "active", NOW())');
                $insertKey->execute([':bot_id' => $botId, ':key' => $newKey]);
            }

            // Update onboarding record
            $updateOnboarding = $pdo->prepare('
                INSERT INTO organization_onboarding (
                    organization_id, current_step, agent_id, agent_name, agent_work_type, system_prompt, updated_at
                ) VALUES (
                    :org_id, 3, :agent_id, :agent_name, :work_type, :prompt, NOW()
                ) ON DUPLICATE KEY UPDATE
                    agent_id = VALUES(agent_id),
                    agent_name = VALUES(agent_name),
                    agent_work_type = VALUES(agent_work_type),
                    system_prompt = VALUES(system_prompt),
                    current_step = GREATEST(current_step, 3),
                    updated_at = NOW()
            ');
            $updateOnboarding->execute([
                ':org_id' => $organizationId,
                ':agent_id' => $botId,
                ':agent_name' => $agentName,
                ':work_type' => $workType,
                ':prompt' => $systemPrompt
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return self::getState($pdo, $organizationId);
    }

    /**
     * Add Manual Text Knowledge Source
     */
    public static function addManualTextKnowledge(
        PDO $pdo,
        int $organizationId,
        int $botId,
        string $title,
        string $content
    ): array {
        $title = trim($title);
        if (mb_strlen($title) < 2) {
            throw new InvalidArgumentException('Source title must be at least 2 characters.');
        }
        if (mb_strlen($title) > 180) {
            throw new InvalidArgumentException('Source title must not exceed 180 characters.');
        }

        $content = trim($content);
        if (mb_strlen($content) < 20) {
            throw new InvalidArgumentException('Knowledge content must contain at least 20 characters of information.');
        }
        if (mb_strlen($content) > 200000) {
            throw new InvalidArgumentException('Knowledge content must not exceed 200,000 characters per manual entry.');
        }

        // Verify bot belongs to organization
        $botStmt = $pdo->prepare('SELECT id FROM bots WHERE id = :id AND organization_id = :org_id LIMIT 1');
        $botStmt->execute([':id' => $botId, ':org_id' => $organizationId]);
        if (!$botStmt->fetch()) {
            throw new RuntimeException('Bot not found or unauthorized.');
        }

        // Calculate size in bytes and enforce storage limit
        $contentBytes = strlen($content);
        SubscriptionEntitlementService::enforceStorageLimit($pdo, $organizationId, $contentBytes);

        $fileHash = hash('sha256', $content);

        // Check if identical content was already added
        $dupStmt = $pdo->prepare('SELECT id, status, file_path FROM documents WHERE bot_id = :bot_id AND file_hash = :hash LIMIT 1');
        $dupStmt->execute([':bot_id' => $botId, ':hash' => $fileHash]);
        $existingDoc = $dupStmt->fetch(PDO::FETCH_ASSOC);

        if ($existingDoc && strtoupper((string) ($existingDoc['status'] ?? '')) !== 'FAILED') {
            throw new InvalidArgumentException('This exact text content has already been added to your agent knowledge.');
        }

        // Save file to storage
        $storageDir = '/var/www/html/storage/documents/' . $botId;
        if (!is_dir($storageDir) && !mkdir($storageDir, 0755, true)) {
            throw new RuntimeException('Unable to initialize storage directory.');
        }

        $safeFileName = 'manual_' . bin2hex(random_bytes(8)) . '.txt';
        $fullPath = $storageDir . '/' . $safeFileName;
        $relativePath = 'storage/documents/' . $botId . '/' . $safeFileName;

        if ($existingDoc && !empty($existingDoc['file_path'])) {
            $oldFullPath = '/var/www/html/' . ltrim((string) $existingDoc['file_path'], '/');
            if (is_file($oldFullPath)) {
                @unlink($oldFullPath);
            }
        }

        if (file_put_contents($fullPath, $content) === false) {
            throw new RuntimeException('Failed to write manual knowledge text to disk.');
        }

        if ($existingDoc) {
            $documentId = (int) $existingDoc['id'];
            $reStmt = $pdo->prepare('
                UPDATE documents
                SET name = :name, file_path = :path, file_type = "text/plain",
                    status = "PROCESSING", error_message = NULL, updated_at = NOW()
                WHERE id = :id
            ');
            $reStmt->execute([
                ':name' => $title,
                ':path' => $relativePath,
                ':id' => $documentId
            ]);
        } else {
            $stmtDoc = $pdo->prepare('
                INSERT INTO documents (bot_id, name, file_path, file_type, status, error_message, file_hash, created_at, updated_at)
                VALUES (:bot_id, :name, :path, "text/plain", "PROCESSING", NULL, :hash, NOW(), NOW())
            ');
            $stmtDoc->execute([
                ':bot_id' => $botId,
                ':name' => $title,
                ':path' => $relativePath,
                ':hash' => $fileHash
            ]);
            $documentId = (int) $pdo->lastInsertId();
        }

        // Ingest into vector store
        $ingestion = new \DocumentIngestionService();
        try {
            $chunkCount = $ingestion->ingest($botId, $documentId, $fullPath, 'text/plain', $organizationId);

            $stmtUpdate = $pdo->prepare('UPDATE documents SET status = "INDEXED", error_message = NULL, updated_at = NOW() WHERE id = :id');
            $stmtUpdate->execute([':id' => $documentId]);

            // Ensure onboarding step reflects progress
            $onbUpdate = $pdo->prepare('UPDATE organization_onboarding SET current_step = GREATEST(current_step, 3), updated_at = NOW() WHERE organization_id = :org_id');
            $onbUpdate->execute([':org_id' => $organizationId]);

            return [
                'success' => true,
                'document_id' => $documentId,
                'name' => $title,
                'status' => 'INDEXED',
                'chunks' => $chunkCount,
                'message' => 'Manual business knowledge indexed successfully.'
            ];
        } catch (Throwable $e) {
            $errMsg = mb_substr($e->getMessage(), 0, 500);
            $stmtFail = $pdo->prepare('UPDATE documents SET status = "FAILED", error_message = :err, updated_at = NOW() WHERE id = :id');
            $stmtFail->execute([':err' => $errMsg, ':id' => $documentId]);
            throw $e;
        }
    }

    /**
     * Retry Failed or Interrupted Knowledge Ingestion Safely
     */
    public static function retryKnowledgeSource(
        PDO $pdo,
        int $organizationId,
        int $botId,
        int $documentId
    ): array {
        $stmt = $pdo->prepare('
            SELECT d.id, d.bot_id, d.name, d.file_path, d.file_type, d.status
            FROM documents d
            INNER JOIN bots b ON b.id = d.bot_id
            WHERE d.id = :doc_id AND d.bot_id = :bot_id AND b.organization_id = :org_id
            LIMIT 1
        ');
        $stmt->execute([
            ':doc_id' => $documentId,
            ':bot_id' => $botId,
            ':org_id' => $organizationId
        ]);
        $doc = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$doc) {
            throw new RuntimeException('Knowledge document not found or access denied.');
        }

        SubscriptionEntitlementService::enforceStorageLimit($pdo, $organizationId, 0);

        $filePath = (string) ($doc['file_path'] ?? '');
        $diskPath = $filePath !== '' ? ('/var/www/html/' . ltrim($filePath, '/')) : '';
        $fileType = (string) ($doc['file_type'] ?? '');

        $pdo->prepare('UPDATE documents SET status = "PROCESSING", error_message = NULL, updated_at = NOW() WHERE id = :id')
            ->execute([':id' => $documentId]);

        try {
            // Clear any partial Qdrant vectors for this document before re-indexing
            try {
                (new \QdrantService())->deleteByDocument($botId, $documentId);
            } catch (Throwable $ignore) {
                error_log('Qdrant deleteByDocument cleanup warning during retry: ' . $ignore->getMessage());
            }

            if ($diskPath !== '' && is_file($diskPath)) {
                $ingestion = new \DocumentIngestionService();
                $chunkCount = $ingestion->ingest($botId, $documentId, $diskPath, $fileType, $organizationId);
            } elseif (preg_match('#^https?://#i', $filePath)) {
                $scraper = new WebScraperService();
                $resolvedIp = null;
                $validatedUrl = $scraper->validateUrl($filePath, $resolvedIp);
                $html = $scraper->fetchHtml($validatedUrl, $resolvedIp);
                $extracted = $scraper->extractContent($html, $validatedUrl);
                if (strlen($extracted['text']) < 30) {
                    throw new RuntimeException('Retried webpage contains insufficient readable text.');
                }

                $storageDir = '/var/www/html/storage/documents/' . $botId;
                if (!is_dir($storageDir) && !mkdir($storageDir, 0755, true)) {
                    throw new RuntimeException('Unable to initialize storage directory.');
                }
                $newFile = $storageDir . '/web_retry_' . $documentId . '.txt';
                file_put_contents($newFile, $extracted['text']);

                $ingestion = new \DocumentIngestionService();
                $chunkCount = $ingestion->ingest($botId, $documentId, $newFile, 'text/plain', $organizationId);
            } else {
                throw new RuntimeException('Source content is no longer available on disk. Please delete this entry and re-upload.');
            }

            $pdo->prepare('UPDATE documents SET status = "INDEXED", error_message = NULL, updated_at = NOW() WHERE id = :id')
                ->execute([':id' => $documentId]);

            return [
                'success' => true,
                'document_id' => $documentId,
                'name' => $doc['name'],
                'status' => 'INDEXED',
                'chunks' => $chunkCount,
                'message' => 'Knowledge source re-indexed successfully.'
            ];
        } catch (Throwable $e) {
            $errMsg = mb_substr($e->getMessage(), 0, 500);
            $pdo->prepare('UPDATE documents SET status = "FAILED", error_message = :err, updated_at = NOW() WHERE id = :id')
                ->execute([':err' => $errMsg, ':id' => $documentId]);
            throw $e;
        }
    }

    /**
     * Delete Knowledge Source (Database + Disk File + Qdrant Vectors)
     */
    public static function deleteKnowledgeSource(
        PDO $pdo,
        int $organizationId,
        int $botId,
        int $documentId
    ): array {
        // Verify document belongs to bot belonging to organization
        $stmt = $pdo->prepare('
            SELECT d.id, d.file_path
            FROM documents d
            JOIN bots b ON b.id = d.bot_id
            WHERE d.id = :doc_id AND d.bot_id = :bot_id AND b.organization_id = :org_id
            LIMIT 1
        ');
        $stmt->execute([
            ':doc_id' => $documentId,
            ':bot_id' => $botId,
            ':org_id' => $organizationId
        ]);
        $doc = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$doc) {
            throw new RuntimeException('Knowledge document not found or access denied.');
        }

        // Purge vector chunks from Qdrant
        try {
            (new \QdrantService())->deleteByDocument($botId, $documentId);
        } catch (Throwable $e) {
            error_log("Qdrant deleteByDocument warning for doc {$documentId}: " . $e->getMessage());
        }

        // Delete physical file if exists
        $filePath = '/var/www/html/' . ltrim((string) ($doc['file_path'] ?? ''), '/');
        if (!empty($doc['file_path']) && file_exists($filePath)) {
            @unlink($filePath);
        }

        // Delete from database
        $pdo->prepare('DELETE FROM document_chunks WHERE document_id = :id')->execute([':id' => $documentId]);
        $delStmt = $pdo->prepare('DELETE FROM documents WHERE id = :id');
        $delStmt->execute([':id' => $documentId]);

        return [
            'success' => true,
            'message' => 'Knowledge source removed successfully.'
        ];
    }

    /**
     * Verify Live Website Widget Installation (with SSRF protection)
     */
    public static function verifyWebsiteInstallation(
        PDO $pdo,
        int $organizationId,
        int $botId,
        string $url
    ): array {
        $url = trim($url);
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'https://' . $url;
        }

        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            throw new InvalidArgumentException('Please enter a valid website URL.');
        }

        $scraper = new WebScraperService();
        $resolvedIp = null;
        $url = $scraper->validateUrl($url, $resolvedIp);

        $host = parse_url($url, PHP_URL_HOST);
        if (!$host) {
            throw new InvalidArgumentException('Invalid website domain format.');
        }
        $cleanDomain = strtolower(trim($host));

        // Verify bot belongs to organization
        $botStmt = $pdo->prepare('SELECT id FROM bots WHERE id = :id AND organization_id = :org_id LIMIT 1');
        $botStmt->execute([':id' => $botId, ':org_id' => $organizationId]);
        if (!$botStmt->fetch()) {
            throw new RuntimeException('Bot not found or unauthorized.');
        }

        // Fetch active API key for bot
        $keyStmt = $pdo->prepare('SELECT public_key FROM api_keys WHERE bot_id = :bot_id AND status = "active" LIMIT 1');
        $keyStmt->execute([':bot_id' => $botId]);
        $keyRow = $keyStmt->fetch(PDO::FETCH_ASSOC);
        $publicKey = $keyRow ? $keyRow['public_key'] : '';

        if (empty($publicKey)) {
            throw new RuntimeException('Bot has no active widget API key.');
        }

        // Authorize domain in bot_domains (not yet verified)
        $domainStmt = $pdo->prepare('
            INSERT INTO bot_domains (bot_id, domain, verified, created_at)
            VALUES (:bot_id, :domain, 0, NOW())
            ON DUPLICATE KEY UPDATE domain = VALUES(domain)
        ');
        $domainStmt->execute([':bot_id' => $botId, ':domain' => $cleanDomain]);

        // Fetch website HTML safely using pinned DNS & redirect checks in WebScraperService
        $found = false;
        $fetchError = null;
        $verifySsl = (getenv('APP_ENV') === 'production');

        try {
            $htmlContent = $scraper->fetchHtml($url, $resolvedIp, $verifySsl);
            $hasScript = str_contains($htmlContent, 'widget.js');
            $hasKey = str_contains($htmlContent, $publicKey);
            if ($hasScript && $hasKey) {
                $found = true;
            }
        } catch (Throwable $e) {
            $fetchError = $e->getMessage();
        }

        if ($found) {
            // Mark domain verified in bot_domains
            $verifyStmt = $pdo->prepare('UPDATE bot_domains SET verified = 1 WHERE bot_id = :bot_id AND domain = :domain');
            $verifyStmt->execute([':bot_id' => $botId, ':domain' => $cleanDomain]);

            // Update onboarding record
            $onbStmt = $pdo->prepare('
                UPDATE organization_onboarding
                SET website_url = :url,
                    website_connected = 1,
                    website_skipped = 0,
                    current_step = GREATEST(current_step, 5),
                    updated_at = NOW()
                WHERE organization_id = :org_id
            ');
            $onbStmt->execute([':url' => $url, ':org_id' => $organizationId]);

            return [
                'success' => true,
                'status' => 'connected',
                'verified' => true,
                'domain' => $cleanDomain,
                'message' => 'Widget verified successfully! Your AI agent is now connected to your website.'
            ];
        }

        // Verification failed (not found or unreachable)
        $onbStmt = $pdo->prepare('
            UPDATE organization_onboarding
            SET website_url = :url,
                website_connected = 0,
                updated_at = NOW()
            WHERE organization_id = :org_id
        ');
        $onbStmt->execute([':url' => $url, ':org_id' => $organizationId]);

        return [
            'success' => false,
            'status' => 'failed',
            'verified' => false,
            'domain' => $cleanDomain,
            'error' => $fetchError
                ? "Unable to reach your website ({$fetchError}). Please verify the URL is live and accessible."
                : "Widget snippet with key '{$publicKey}' was not detected on {$url}. Please make sure you pasted the code before </body> and published your site."
        ];
    }

    /**
     * Skip Website Connection Step (Strictly does NOT mark as connected or verified)
     */
    public static function skipWebsiteStep(
        PDO $pdo,
        int $organizationId,
        ?string $url
    ): array {
        $url = $url !== null ? trim($url) : '';

        $stmt = $pdo->prepare('
            UPDATE organization_onboarding
            SET website_url = :url,
                website_connected = 0,
                website_skipped = 1,
                current_step = GREATEST(current_step, 5),
                updated_at = NOW()
            WHERE organization_id = :org_id
        ');
        $stmt->execute([
            ':url' => $url !== '' ? $url : null,
            ':org_id' => $organizationId
        ]);

        return self::getState($pdo, $organizationId);
    }

    /**
     * Complete Onboarding (Requires Business Name, Active AI Agent, and >= 1 INDEXED Knowledge Source)
     */
    public static function completeOnboarding(
        PDO $pdo,
        int $organizationId
    ): array {
        // 1. Verify onboarding business details & agent exist
        $onbStmt = $pdo->prepare('SELECT business_name, agent_id FROM organization_onboarding WHERE organization_id = :org_id LIMIT 1');
        $onbStmt->execute([':org_id' => $organizationId]);
        $onb = $onbStmt->fetch(PDO::FETCH_ASSOC);

        if (!$onb || trim((string) ($onb['business_name'] ?? '')) === '') {
            throw new InvalidArgumentException('Please complete Step 1 (Business Information) before finishing onboarding.');
        }

        // 2. Verify active bot exists for this organization
        $botStmt = $pdo->prepare('SELECT id FROM bots WHERE organization_id = :org_id AND status = "active" ORDER BY id ASC LIMIT 1');
        $botStmt->execute([':org_id' => $organizationId]);
        $bot = $botStmt->fetch(PDO::FETCH_ASSOC);
        if (!$bot) {
            throw new InvalidArgumentException('Please configure an active AI agent in Step 2 before completing onboarding.');
        }

        // 3. Verify at least 1 INDEXED knowledge source exists for this organization's bots
        $knowStmt = $pdo->prepare('
            SELECT COUNT(*)
            FROM documents d
            INNER JOIN bots b ON b.id = d.bot_id
            WHERE b.organization_id = :org_id AND d.status = "INDEXED"
        ');
        $knowStmt->execute([':org_id' => $organizationId]);
        $indexedCount = (int) $knowStmt->fetchColumn();

        if ($indexedCount < 1) {
            throw new InvalidArgumentException('At least 1 successfully INDEXED knowledge source is required before completing onboarding.');
        }

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('
                UPDATE organization_onboarding
                SET is_completed = 1,
                    completed_at = NOW(),
                    current_step = 5,
                    updated_at = NOW()
                WHERE organization_id = :org_id
            ');
            $stmt->execute([':org_id' => $organizationId]);

            $orgStmt = $pdo->prepare('
                UPDATE organizations
                SET onboarding_completed = 1,
                    updated_at = NOW()
                WHERE id = :org_id
            ');
            $orgStmt->execute([':org_id' => $organizationId]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return [
            'success' => true,
            'message' => 'Onboarding completed successfully!',
            'redirect' => '/dashboard/'
        ];
    }
}
