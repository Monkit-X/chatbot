<?php

declare(strict_types=1);

namespace App\Services\Channels;

use App\Services\Channels\Adapters\GmailAdapter;
use App\Services\Channels\Adapters\InstagramAdapter;
use App\Services\Channels\Adapters\MessengerAdapter;
use App\Services\Channels\Adapters\MicrosoftEmailAdapter;
use App\Services\Channels\Adapters\TelegramAdapter;
use App\Services\Channels\Adapters\WhatsAppAdapter;
use InvalidArgumentException;

/**
 * Central registry mapping active channel types to their ChannelAdapterInterface implementation.
 * Active adapters: `whatsapp`, `telegram`, `instagram`, `messenger`, `email_gmail`, `email_microsoft`.
 */
class ChannelRegistry
{
    /**
     * Supported active channel adapters.
     *
     * @return array<int, string>
     */
    public static function activeChannelTypes(): array
    {
        return ['whatsapp', 'telegram', 'instagram', 'messenger', 'email_gmail', 'email_microsoft'];
    }

    public static function isSupported(string $channelType): bool
    {
        return in_array(strtolower(trim($channelType)), self::activeChannelTypes(), true);
    }

    public static function getAdapter(string $channelType): ChannelAdapterInterface
    {
        $clean = strtolower(trim($channelType));
        return match ($clean) {
            'whatsapp' => new WhatsAppAdapter(),
            'telegram' => new TelegramAdapter(),
            'instagram' => new InstagramAdapter(),
            'messenger' => new MessengerAdapter(),
            'email_gmail' => new GmailAdapter(),
            'email_microsoft' => new MicrosoftEmailAdapter(),
            default => throw new InvalidArgumentException("Unsupported or unimplemented channel adapter: {$channelType}"),
        };
    }
}
