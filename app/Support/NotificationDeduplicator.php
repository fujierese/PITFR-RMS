<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * FIX-05: one notification event = one email (and one in-app notice) per recipient.
 *
 * A notification is fingerprinted by recipient, channel, class and content (volatile
 * timestamps ignored). The fingerprint is stored only AFTER a successful send, and an
 * identical notification within the window is skipped. So:
 *   - the same event sent twice (overlapping triggers, a recipient listed twice, a
 *     re-run of the after-response queue) goes out once;
 *   - a retry of a send that FAILED still goes out (nothing was stored);
 *   - different events, or the same event for different requests, are not affected.
 */
class NotificationDeduplicator
{
    private const VOLATILE_KEYS = ['updated_at', 'created_at', 'sent_at', 'time', 'timestamp'];

    public static function windowSeconds(): int
    {
        return max(0, (int) config('pitfr.notification_dedupe_seconds', 120));
    }

    public static function key(object $notifiable, object $notification, string $channel): string
    {
        $recipient = $notifiable::class . ':' . (method_exists($notifiable, 'getKey') ? $notifiable->getKey() : spl_object_id($notifiable));

        return 'pitfr:notified:' . sha1($channel . '|' . $recipient . '|' . $notification::class . '|' . self::content($notifiable, $notification));
    }

    /** True when this exact notification was already delivered to this recipient recently. */
    public static function isDuplicate(object $notifiable, object $notification, string $channel): bool
    {
        if (self::windowSeconds() === 0) {
            return false;
        }
        $duplicate = (bool) rescue(fn () => Cache::has(self::key($notifiable, $notification, $channel)), false, false);
        if ($duplicate) {
            Log::info('Duplicate notification skipped.', [
                'notification' => $notification::class,
                'channel' => $channel,
                'notifiable_id' => method_exists($notifiable, 'getKey') ? $notifiable->getKey() : null,
            ]);
        }

        return $duplicate;
    }

    public static function markSent(object $notifiable, object $notification, string $channel): void
    {
        if (self::windowSeconds() === 0) {
            return;
        }
        rescue(fn () => Cache::put(self::key($notifiable, $notification, $channel), now()->getTimestamp(), now()->addSeconds(self::windowSeconds())), null, false);
    }

    private static function content(object $notifiable, object $notification): string
    {
        $payload = null;
        foreach (['toArray', 'toDatabase'] as $method) {
            if (method_exists($notification, $method)) {
                $payload = rescue(fn () => $notification->{$method}($notifiable), null, false);
                if (is_array($payload)) {
                    break;
                }
            }
        }
        if (! is_array($payload)) {
            // No array form (e.g. password emails): use the notification's own data.
            $payload = [];
            foreach (get_object_vars($notification) as $name => $value) {
                if (in_array($name, ['id', 'connection', 'queue', 'delay', 'afterCommit', 'chainConnection', 'chainQueue', 'chainCatchCallbacks', 'middleware', 'chained', 'locale'], true)) {
                    continue;
                }
                $payload[$name] = $value instanceof Model ? $value::class . ':' . $value->getKey() : (is_scalar($value) || $value === null || is_array($value) ? $value : get_debug_type($value));
            }
        }

        return json_encode(self::withoutVolatile($payload)) ?: '';
    }

    private static function withoutVolatile(array $payload): array
    {
        foreach ($payload as $key => $value) {
            if (in_array($key, self::VOLATILE_KEYS, true)) {
                unset($payload[$key]);
            } elseif (is_array($value)) {
                $payload[$key] = self::withoutVolatile($value);
            }
        }

        return $payload;
    }
}
