<?php

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;

try {
    $pdo = Database::getConnection();

    // Ensure Enterprise plan allows up to 50 agents
    $pdo->exec('UPDATE plans SET max_agents = 50 WHERE id = 4');

    // Ensure organization 1 has Enterprise subscription
    $pdo->exec('UPDATE organization_subscriptions SET plan_id = 4 WHERE organization_id = 1');

    $organizationId = 1;

    // Check if agents already exist for org 1
    $existing = $pdo->query('SELECT id, name, slug FROM bots WHERE organization_id = 1')->fetchAll(PDO::FETCH_ASSOC);
    $existingSlugs = array_column($existing, 'slug');

    $agentsSeed = [
        [
            'name' => 'Sales Assistant',
            'slug' => 'sales-assistant-agent',
            'description' => 'Property inquiries and pricing',
            'icon' => 'bot',
            'icon_color' => 'dark',
            'type' => 'PDF',
            'source_count' => 1,
            'status' => 'active',
            'processing_progress' => 100,
            'indexed_count' => 320,
            'indexed_unit' => 'chunks',
            'total_conversations' => 1340,
            'resolution_rate' => 85,
            'avg_response_time' => 12,
            'updated_at' => '2026-09-26 10:00:00'
        ],
        [
            'name' => 'Support Bot',
            'slug' => 'support-bot-agent',
            'description' => 'Customer support and FAQs',
            'icon' => 'headset',
            'icon_color' => 'blue',
            'type' => 'Website',
            'source_count' => 3, // displays Website +2
            'status' => 'processing',
            'processing_progress' => 60,
            'indexed_count' => 0,
            'indexed_unit' => 'items',
            'total_conversations' => 1240,
            'resolution_rate' => 88,
            'avg_response_time' => 12,
            'updated_at' => '2026-09-26 09:30:00'
        ],
        [
            'name' => 'Lead Qualifier',
            'slug' => 'lead-qualifier-agent',
            'description' => 'Qualify and collect details',
            'icon' => 'file-text',
            'icon_color' => 'amber',
            'type' => 'All Channels',
            'source_count' => 1,
            'status' => 'active',
            'processing_progress' => 100,
            'indexed_count' => 48,
            'indexed_unit' => 'items',
            'total_conversations' => 1240,
            'resolution_rate' => 88,
            'avg_response_time' => 12,
            'updated_at' => '2026-09-25 15:45:00'
        ],
        [
            'name' => 'Property Advisor',
            'slug' => 'property-advisor-agent',
            'description' => 'Recommendations and project info',
            'icon' => 'home',
            'icon_color' => 'rose',
            'type' => 'Instagram',
            'source_count' => 3, // displays Instagram +2
            'status' => 'paused',
            'processing_progress' => 100,
            'indexed_count' => 0,
            'indexed_unit' => 'items',
            'total_conversations' => 1180,
            'resolution_rate' => 88,
            'avg_response_time' => 12,
            'updated_at' => '2026-09-24 11:20:00'
        ],
        [
            'name' => 'FAQ Bot',
            'slug' => 'faq-bot-agent',
            'description' => 'General property questions',
            'icon' => 'message-square',
            'icon_color' => 'cyan',
            'type' => 'Website Chat',
            'source_count' => 1,
            'status' => 'active',
            'processing_progress' => 100,
            'indexed_count' => 1250,
            'indexed_unit' => 'rows',
            'total_conversations' => 960,
            'resolution_rate' => 92,
            'avg_response_time' => 10,
            'updated_at' => '2026-09-23 16:10:00'
        ]
    ];

    // Also update existing "Monk IT X AI Bot" if present to have good stats
    $pdo->exec("UPDATE bots SET 
        description = COALESCE(description, 'Official conversational assistant for Monk IT X'),
        type = 'Website Chat',
        indexed_count = 520,
        indexed_unit = 'chunks',
        total_conversations = 2100,
        resolution_rate = 94,
        avg_response_time = 8,
        icon = 'bot',
        icon_color = 'indigo'
        WHERE organization_id = 1 AND slug = 'monkitx-ai-bot'");

    $insertStmt = $pdo->prepare('INSERT INTO bots (
        organization_id, name, slug, description, icon, icon_color, type, source_count,
        status, processing_progress, indexed_count, indexed_unit, total_conversations,
        resolution_rate, avg_response_time, model, created_at, updated_at
    ) VALUES (
        ?, ?, ?, ?, ?, ?, ?, ?,
        ?, ?, ?, ?, ?,
        ?, ?, "qwen3:1.7b", ?, ?
    )');

    $inserted = 0;
    foreach ($agentsSeed as $agent) {
        if (!in_array($agent['slug'], $existingSlugs, true)) {
            $insertStmt->execute([
                $organizationId,
                $agent['name'],
                $agent['slug'],
                $agent['description'],
                $agent['icon'],
                $agent['icon_color'],
                $agent['type'],
                $agent['source_count'],
                $agent['status'],
                $agent['processing_progress'],
                $agent['indexed_count'],
                $agent['indexed_unit'],
                $agent['total_conversations'],
                $agent['resolution_rate'],
                $agent['avg_response_time'],
                $agent['updated_at'],
                $agent['updated_at']
            ]);
            $inserted++;
        }
    }

    echo "Seed completed successfully. Inserted {$inserted} agents.\n";

} catch (\Throwable $e) {
    echo "Seed error: " . $e->getMessage() . "\n";
    exit(1);
}

