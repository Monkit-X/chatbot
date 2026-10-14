const { spawnSync } = require('child_process');

const phpCode = `
require 'app/Database/Database.php';
$pdo = App\\Database\\Database::getConnection();
$pdo->exec("UPDATE organizations SET name = 'Monk IT X' WHERE id = 1");
$pdo->exec("UPDATE organization_settings SET support_email = NULL, website = NULL, timezone = 'UTC', date_format = 'YYYY-MM-DD', notification_preferences = JSON_OBJECT('lead_alerts', true, 'conversation_alerts', true, 'quota_alerts', true) WHERE organization_id = 1");
echo "RESET_SUCCESS\\n";
`;

const res = spawnSync('docker', ['exec', '-i', 'ai-chatbot-php-1', 'php', '-r', phpCode], { encoding: 'utf8' });
console.log(res.stdout);
