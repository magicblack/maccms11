<?php

declare(strict_types=1);

namespace app\common\service\alert\channel;

/**
 * Telegram 渠道。`monitor.telegram_token`、`monitor.telegram_chat_id` 二者必填（缺任一
 * `not_configured`，不发请求）。POST `https://api.telegram.org/bot<token>/sendMessage`，JSON `{chat_id, text, parse_mode: "HTML"}`，
 * `text = "<b>" . 转义(标题) . "</b>\n" . 转义(正文)`（`htmlspecialchars` `ENT_QUOTES`）。token 在 URL 路径里，任何日志都不得出现 URL。
 */
final class TelegramAlertChannel extends AbstractHttpAlertChannel
{
    public function send(string $subject, string $body, array $context): array
    {
        $token  = $this->configString('telegram_token');
        $chatId = $this->configString('telegram_chat_id');
        if ($token === '' || $chatId === '') {
            return self::fail('not_configured');
        }

        $payload = [
            'chat_id'    => $chatId,
            'text'       => '<b>' . htmlspecialchars($subject, ENT_QUOTES) . "</b>\n" . htmlspecialchars($body, ENT_QUOTES),
            'parse_mode' => 'HTML',
        ];

        $result = $this->post(
            'https://api.telegram.org/bot' . $token . '/sendMessage',
            (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ['Content-Type' => 'application/json'],
        );

        return is_string($result) ? self::fail($result) : self::success();
    }
}
