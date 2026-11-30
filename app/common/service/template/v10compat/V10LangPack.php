<?php

declare(strict_types=1);

namespace app\common\service\template\v10compat;

/**
 * v10 `lang()` 在模板里用到的词条。
 *
 * 取自 maccms10 `application/lang/{zh-cn,zh-tw,en-us,ja-jp,ko-kr,de-de,es-es,fr-fr,pt-pt}.php` 原文，按 v11 语言码排列。
 * v10 原文未翻译或缺重音的三处（de `just`、es/pt 的 `login_required`）按偏离类 3（v10 明显 bug）改成真实译文。
 * 只收 v10 默认模板（`{php}` 块以外）与 `mac_friend_date()` 用到的词条；不在表里的键返回键名本身（v10 `lang()` 查不到时同样返回键名）。
 */
final class V10LangPack
{
    /** @var array<string, array<string, string>> */
    private const WORDS = [
        'just'                            => ['zh-Hans' => '刚刚', 'zh-Hant' => '剛剛', 'en' => 'Just Now', 'ja' => 'たった今', 'ko' => '방금', 'de' => 'gerade eben', 'es' => 'Justo ahora', 'fr' => 'À l\'instant', 'pt' => 'Agora mesmo'],
        'year'                            => ['zh-Hans' => '年', 'zh-Hant' => '年', 'en' => 'Year', 'ja' => '年', 'ko' => '년', 'de' => 'Jahr', 'es' => 'Año', 'fr' => 'Année', 'pt' => 'Ano'],
        'month'                           => ['zh-Hans' => '月', 'zh-Hant' => '月', 'en' => 'Month', 'ja' => '月', 'ko' => '월', 'de' => 'Monat', 'es' => 'Mes', 'fr' => 'Mois', 'pt' => 'Mês'],
        'day'                             => ['zh-Hans' => '日', 'zh-Hant' => '日', 'en' => 'Day', 'ja' => '日', 'ko' => '일', 'de' => 'Tag', 'es' => 'Día', 'fr' => 'Jour', 'pt' => 'Dia'],
        'day_after_tomorrow'              => ['zh-Hans' => '后天', 'zh-Hant' => '後天', 'en' => 'Day After Tomorrow', 'ja' => '明後日', 'ko' => '모레', 'de' => 'übermorgen', 'es' => 'Pasado Mañana', 'fr' => 'Après-demain', 'pt' => 'Depois de amanhã'],
        'tomorrow'                        => ['zh-Hans' => '明天', 'zh-Hant' => '明天', 'en' => 'Tomorrow', 'ja' => '明日', 'ko' => '내일', 'de' => 'Morgen', 'es' => 'Mañana', 'fr' => 'Demain', 'pt' => 'Amanhã'],
        'seconds_ago'                     => ['zh-Hans' => '秒前', 'zh-Hant' => '秒前', 'en' => 'seconds ago', 'ja' => '秒前', 'ko' => '초 전', 'de' => 'vor Sekunden', 'es' => 'segundos antes', 'fr' => 'Il y a quelques secondes', 'pt' => 'Segundos atrás'],
        'minutes_ago'                     => ['zh-Hans' => '分钟前', 'zh-Hant' => '分鐘前', 'en' => 'minutes ago', 'ja' => '分前', 'ko' => '분 전', 'de' => 'vor Minuten', 'es' => 'minutos antes', 'fr' => 'Il y a quelques minutes', 'pt' => 'Minutos atrás'],
        'hours_ago'                       => ['zh-Hans' => '小时前', 'zh-Hant' => '小時前', 'en' => 'hours ago', 'ja' => '時間前', 'ko' => '시간 전', 'de' => 'vor Stunden', 'es' => 'horas antes', 'fr' => 'Il y a quelques heures', 'pt' => 'Horas atrás'],
        'yesterday'                       => ['zh-Hans' => '昨天', 'zh-Hant' => '昨天', 'en' => 'Yesterday', 'ja' => '昨日', 'ko' => '어제', 'de' => 'gestern', 'es' => 'Ayer', 'fr' => 'Hier', 'pt' => 'Ontem'],
        'day_before_yesterday'            => ['zh-Hans' => '前天', 'zh-Hant' => '前天', 'en' => 'Day Before Yesterday', 'ja' => '一昨日', 'ko' => '그저께', 'de' => 'vorgestern', 'es' => 'Anteayer', 'fr' => 'Avant-hier', 'pt' => 'Anteontem'],
        'chatroom/login_required'         => ['zh-Hans' => '请先登录', 'zh-Hant' => '請先登入', 'en' => 'Please login first', 'ja' => 'ログインしてください', 'ko' => '로그인이 필요합니다', 'de' => 'Bitte einloggen', 'es' => 'Inicie sesión primero', 'fr' => 'Veuillez vous connecter', 'pt' => 'Faça login primeiro'],
        'index/ai_chat_input_placeholder' => ['zh-Hans' => '任何问题都可以提哦', 'zh-Hant' => '任何問題都可以提喔', 'en' => 'Ask me anything', 'ja' => 'どんな質問でもどうぞ', 'ko' => '어떤 질문이든 입력해 보세요', 'de' => 'Sie können jede Frage stellen', 'es' => 'Puedes preguntar cualquier cosa', 'fr' => 'Vous pouvez poser n\'importe quelle question', 'pt' => 'Pode fazer qualquer pergunta'],
        'index/ai_chat_nav_all'           => ['zh-Hans' => '全部', 'zh-Hant' => '全部', 'en' => 'All', 'ja' => 'すべて', 'ko' => '전체', 'de' => 'Alle', 'es' => 'Todo', 'fr' => 'Tout', 'pt' => 'Tudo'],
        'index/ai_chat_nav_brand'         => ['zh-Hans' => '问AI', 'zh-Hant' => '問AI', 'en' => 'Ask AI', 'ja' => 'AIに質問', 'ko' => 'AI에게 묻기', 'de' => 'KI fragen', 'es' => 'Preguntar a la IA', 'fr' => 'Demander à l’IA', 'pt' => 'Perguntar à IA'],
        'index/ai_chat_nav_cancel'        => ['zh-Hans' => '取消', 'zh-Hant' => '取消', 'en' => 'Cancel', 'ja' => 'キャンセル', 'ko' => '취소', 'de' => 'Abbrechen', 'es' => 'Cancelar', 'fr' => 'Annuler', 'pt' => 'Cancelar'],
        'index/ai_chat_prompt_empty'      => ['zh-Hans' => '请输入问题获取AI回答', 'zh-Hant' => '請輸入問題獲取AI回答', 'en' => 'Ask a question to get an AI answer', 'ja' => '質問を入力してAIの回答を取得してください', 'ko' => '질문을 입력하면 AI 답변을 받을 수 있습니다', 'de' => 'Stellen Sie eine Frage, um eine KI-Antwort zu erhalten', 'es' => 'Escribe una pregunta para obtener una respuesta de IA', 'fr' => 'Saisissez une question pour obtenir une réponse IA', 'pt' => 'Introduza uma pergunta para obter resposta da IA'],
        'index/ai_chat_send'              => ['zh-Hans' => '发送', 'zh-Hant' => '送出', 'en' => 'Send', 'ja' => '送信', 'ko' => '보내기', 'de' => 'Senden', 'es' => 'Enviar', 'fr' => 'Envoyer', 'pt' => 'Enviar'],
    ];

    private function __construct()
    {
    }

    public static function get(string $key, string $lang): string
    {
        $words = self::WORDS[$key] ?? null;
        if ($words === null) {
            return $key;
        }

        return $words[$lang] ?? $words['zh-Hans'];
    }

    public static function has(string $key): bool
    {
        return isset(self::WORDS[$key]);
    }
}
