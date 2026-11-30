<?php

declare(strict_types=1);

namespace app\common\service\plugin\kanjutheme;

/**
 * kanjutheme 插件配置字段的 label / help 文案（至少 zh-Hans + en）。
 */
final class KanjuThemeText
{
    /**
     * @return array<string, string>
     */
    public static function all(string $key): array
    {
        $map = [
            'cfg_short_drama_type_id'     => ['zh-Hans' => '短剧分类', 'en' => 'Short drama category'],
            'cfg_short_drama_type_id_tip' => [
                'zh-Hans' => '指定首页「短剧」竖滑取片的视频分类。不选时，会按分类名称「短剧」自动尝试匹配。',
                'en'      => 'Video category for the home short-drama strip. If unset, the site tries to match a category named 短剧.',
            ],
            'cfg_midnight_type_id'     => ['zh-Hans' => '午夜剧场分类', 'en' => 'Midnight theater category'],
            'cfg_midnight_type_id_tip' => [
                'zh-Hans' => '勾选纳入「午夜剧场」的视频分类，可多选。片单、动态、热门等都只从这些分类取片；留空表示未配置内容池。',
                'en'      => 'Pick one or more video categories for Midnight Theater (playlist, feed, hot picks, etc.). Empty means no pool is configured.',
            ],
            'cfg_midnight_eth_type_ids'     => ['zh-Hans' => '伦理区分类', 'en' => 'Ethics tab categories'],
            'cfg_midnight_eth_type_ids_tip' => [
                'zh-Hans' => '只影响午夜剧场里「伦理」标签展示哪些分类。不选则与上面的「午夜剧场分类」一致。',
                'en'      => 'Categories listed only on the Ethics tab inside Midnight Theater. Empty uses the Midnight Theater categories above.',
            ],
            'cfg_midnight_eth_cover'     => ['zh-Hans' => '伦理区封面适配', 'en' => 'Ethics tab cover fit'],
            'cfg_midnight_eth_cover_tip' => [
                'zh-Hans' => '伦理区卡片偏竖长。横版封面容易被裁成细条时，可试「横版 16:9」铺满，或「完整显示」保留整图。',
                'en'      => 'Ethics cards are tall. For wide covers that look like a thin strip, try Wide 16:9 fill or Show whole cover (no crop).',
            ],
            'cfg_sec_movie_type_id'         => ['zh-Hans' => '高分电影分类', 'en' => 'Top movies category'],
            'cfg_sec_movie_type_id_tip'     => ['zh-Hans' => '留空则用名为「电影」的顶级视频分类，按评分取片', 'en' => 'Empty uses the top-level vod type named 电影, ordered by score'],
            'cfg_sec_hot_movie_type_id'     => ['zh-Hans' => '电影热播分类', 'en' => 'Popular movies category'],
            'cfg_sec_hot_movie_type_id_tip' => ['zh-Hans' => '留空则用名为「电影」的顶级视频分类，按点击取片', 'en' => 'Empty uses the top-level vod type named 电影, ordered by hits'],
            'cfg_sec_kr_type_id'            => ['zh-Hans' => '韩剧在追分类', 'en' => 'K-drama category'],
            'cfg_sec_kr_type_id_tip'        => ['zh-Hans' => '留空则用名为「电视剧」的顶级视频分类', 'en' => 'Empty uses the top-level vod type named 电视剧'],
            'cfg_sec_us_type_id'            => ['zh-Hans' => '美剧推荐分类', 'en' => 'US shows category'],
            'cfg_sec_us_type_id_tip'        => ['zh-Hans' => '留空则用名为「综艺」的顶级视频分类', 'en' => 'Empty uses the top-level vod type named 综艺'],
            'cfg_sec_cn_type_id'            => [
                'zh-Hans' => '国产新剧分类',
                'zh-Hant' => '國產新劇分類',
                'en'      => 'New Chinese dramas category',
                'ja'      => '中国ドラマ（新作）カテゴリ',
                'ko'      => '중국 신작 드라마 카테고리',
                'de'      => 'Kategorie „Neue chinesische Serien“',
                'es'      => 'Categoría de dramas chinos nuevos',
                'fr'      => 'Catégorie « nouvelles séries chinoises »',
                'pt'      => 'Categoria de dramas chineses novos',
            ],
            'cfg_sec_cn_type_id_tip' => [
                'zh-Hans' => '留空则优先匹配名为「国产新剧」的分类，其次「国产剧」，再次「连续剧」，按更新时间取片',
                'zh-Hant' => '留空則優先匹配名為「国产新剧」的分類，其次「国产剧」，再次「连续剧」，按更新時間取片',
                'en'      => 'Empty matches a type named 国产新剧 first, then 国产剧, then 连续剧, ordered by update time',
                'ja'      => '未設定の場合は名前が「国产新剧」のカテゴリを優先し、次に「国产剧」、最後に「连续剧」を使用し、更新日時順に取得します',
                'ko'      => '비워 두면 이름이 「国产新剧」인 카테고리를 먼저, 그다음 「国产剧」, 마지막으로 「连续剧」 카테고리를 사용해 업데이트 시간순으로 가져옵니다',
                'de'      => 'Leer bevorzugt eine Kategorie namens „国产新剧“, dann „国产剧“, dann „连续剧“, sortiert nach Aktualisierungszeit',
                'es'      => 'Si se deja vacío, se prefiere una categoría llamada «国产新剧», luego «国产剧» y por último «连续剧», ordenadas por fecha de actualización',
                'fr'      => 'Vide privilégie une catégorie nommée « 国产新剧 », puis « 国产剧 », puis « 连续剧 », triées par date de mise à jour',
                'pt'      => 'Vazio prefere uma categoria chamada «国产新剧», depois «国产剧» e por fim «连续剧», ordenadas pela data de atualização',
            ],
            'cfg_hero_suggest_chips'     => ['zh-Hans' => '推荐输入', 'en' => 'Suggested prompts'],
            'cfg_hero_suggest_chips_tip' => [
                'zh-Hans' => '首页「推荐输入」芯片；每项「显示文案」或「显示文案|搜索词」。空则不展示该行。点击会新建 AI 会话。',
                'en'      => 'Home “Suggested prompts” chips; each item is “label” or “label|query”. Empty hides the row. Click starts a new AI session.',
            ],
            // 追剧日历：合进主配套 tab；文案以 zh-Hans 清晰说明为准（TASK-cal-merge-tab）
            'cfg_group_watch_calendar' => [
                'zh-Hans' => '追剧日历', 'zh-Hant' => '追劇日曆', 'en' => 'Watch calendar',
                'ja'      => '視聴カレンダー', 'ko' => '시청 캘린더', 'de' => 'Watch-Kalender',
                'es'      => 'Calendario de series', 'fr' => 'Calendrier de visionnage', 'pt' => 'Calendário de séries',
            ],
            'cfg_cal_auto_enabled' => [
                'zh-Hans' => '是否按规则自动往周历填片',
                'zh-Hant' => '是否按規則自動往週曆填片',
                'en'      => 'Auto-fill calendar from rules',
                'ja'      => '規則で週カレンダーへ自動投入', 'ko' => '규칙으로 주간 캘린더 자동 채우기',
                'de'      => 'Kalender automatisch nach Regeln füllen', 'es' => 'Rellenar calendario por reglas',
                'fr'      => 'Remplir le calendrier selon les règles', 'pt' => 'Preencher calendário por regras',
            ],
            'cfg_cal_auto_enabled_tip' => [
                'zh-Hans' => '开启后按周快照定排期写入未来日；关闭则未来日只保留钉。今天及以前已展示日冻结，重建不改。保存后须等定时 03:40 / CLI 重建未来日。',
                'zh-Hant' => '開啟後按週快照定排期寫入未來日；關閉則未來日只保留釘。今天及以前已展示日凍結，重建不改。儲存後須等定時 03:40 / CLI 重建未來日。',
                'en'      => 'On: write future days from the weekly snapshot schedule. Off: future days keep pins only. Today and earlier displayed days are frozen — rebuild does not change them. After save, wait for 03:40 cron / CLI to rebuild future days.',
                'ja'      => 'オンにすると週スナップショットの編成で未来日を書き込みます。オフにすると未来日は固定だけ残ります。今日以前の表示済み日は凍結され、再構築しても変わりません。保存後は定時 03:40 / CLI で未来日を再構築してください。',
                'ko'      => '켜면 주간 스냅샷 편성으로 미래 날짜를 씁니다. 끄면 미래 날짜는 고정만 남깁니다. 오늘 및 이전에 이미 보여 준 날은 동결되어 다시 빌드해도 바뀌지 않습니다. 저장 후 매일 03:40 / CLI로 미래 날짜를 다시 빌드해야 합니다.',
                'de'      => 'Ein: schreibt künftige Tage aus dem Wochen-Snapshot-Plan. Aus: künftige Tage behalten nur Pins. Heute und früher angezeigte Tage sind eingefroren — Neuaufbau ändert sie nicht. Nach dem Speichern auf 03:40-Cron / CLI warten, um künftige Tage neu aufzubauen.',
                'es'      => 'Activado: escribe los días futuros según la programación de la instantánea semanal. Desactivado: los días futuros solo conservan los fijos. Hoy y los días ya mostrados antes quedan congelados; reconstruir no los cambia. Tras guardar, espera el cron 03:40 / CLI para reconstruir los días futuros.',
                'fr'      => 'Activé : écrit les jours futurs selon le planning du snapshot hebdomadaire. Désactivé : les jours futurs ne gardent que les épinglés. Aujourd’hui et les jours déjà affichés sont gelés — une reconstruction ne les change pas. Après enregistrement, attendre le cron 03:40 / CLI pour reconstruire les jours futurs.',
                'pt'      => 'Ligado: grava os dias futuros conforme a programação do snapshot semanal. Desligado: dias futuros ficam só com fixados. Hoje e dias já exibidos antes ficam congelados — reconstruir não os altera. Depois de salvar, aguarde o cron 03:40 / CLI para reconstruir os dias futuros.',
            ],
            'cfg_cal_source_type_ids' => [
                'zh-Hans' => '自动取片的分类',
                'zh-Hant' => '自動取片的分類',
                'en'      => 'Categories for auto-fill',
                'ja'      => '自動取込カテゴリ', 'ko' => '자동 채움 분류',
                'de'      => 'Kategorien für Auto-Füllung', 'es' => 'Categorías para auto-relleno',
                'fr'      => 'Catégories pour remplissage auto', 'pt' => 'Categorias para auto-preenchimento',
            ],
            'cfg_cal_source_type_ids_tip' => [
                'zh-Hans' => '自动填片只扫这些分类；空=不限（全站扫描）。选中根分类会含其子类。',
                'zh-Hant' => '自動填片只掃這些分類；空=不限。選中根分類含其子類。',
                'en'      => 'Auto-fill only these categories; empty = no limit (site-wide). Selecting a root includes its children.',
                'ja'      => '自動投入はこれらのカテゴリだけを対象にします。空欄なら制限なし（サイト全体）。親カテゴリを選ぶと子カテゴリも含みます。',
                'ko'      => '자동 채우기는 이 분류만 대상으로 합니다. 비우면 제한 없음(사이트 전체). 상위 분류를 고르면 하위 분류도 포함됩니다.',
                'de'      => 'Die automatische Füllung durchsucht nur diese Kategorien; leer = keine Einschränkung (ganze Website). Eine Hauptkategorie schließt ihre Unterkategorien ein.',
                'es'      => 'El relleno automático solo recorre estas categorías; vacío = sin límite (todo el sitio). Elegir una categoría raíz incluye sus subcategorías.',
                'fr'      => 'Le remplissage automatique ne parcourt que ces catégories ; vide = aucune limite (tout le site). Choisir une catégorie racine inclut ses sous-catégories.',
                'pt'      => 'O preenchimento automático só percorre estas categorias; vazio = sem limite (site inteiro). Escolher uma categoria raiz inclui as subcategorias.',
            ],
            'cfg_cal_exclude_type_ids' => [
                'zh-Hans' => '排除的分类',
                'zh-Hant' => '排除的分類',
                'en'      => 'Excluded categories',
                'ja'      => '除外カテゴリ', 'ko' => '제외 분류',
                'de'      => 'Ausgeschlossene Kategorien', 'es' => 'Categorías excluidas',
                'fr'      => 'Catégories exclues', 'pt' => 'Categorias excluídas',
            ],
            'cfg_cal_exclude_type_ids_tip' => [
                'zh-Hans' => '这些分类不会进入自动结果（含子类）；「强制置顶」仍可加入，但若同时在「永不进周历的影片」里则排除优先。',
                'zh-Hant' => '這些分類不進自動結果（含子類）；強制置頂仍可加入，但排除影片 ID 優先。',
                'en'      => 'These categories never enter auto results (incl. children). Pins may still add them unless the vod id is excluded.',
                'ja'      => 'これらのカテゴリ（子カテゴリを含む）は自動結果に入りません。「強制固定」では追加できますが、「カレンダーに出さない作品」にも入っていれば除外が優先です。',
                'ko'      => '이 분류(하위 포함)는 자동 결과에 들어가지 않습니다. “강제 고정”으로는 넣을 수 있지만 “캘린더에 넣지 않을 작품”에도 있으면 제외가 우선합니다.',
                'de'      => 'Diese Kategorien (inkl. Unterkategorien) kommen nie in die automatische Auswahl. Fixierte Titel können sie trotzdem hinzufügen – außer der Titel steht auch unter „Nie im Kalender“, dann hat der Ausschluss Vorrang.',
                'es'      => 'Estas categorías (y sus subcategorías) nunca entran en el relleno automático. Los títulos fijados pueden añadirlos igualmente, salvo que el título esté también en «nunca en el calendario»: la exclusión tiene prioridad.',
                'fr'      => 'Ces catégories (sous-catégories comprises) n’entrent jamais dans le remplissage automatique. Les titres épinglés peuvent quand même les ajouter, sauf si le titre figure aussi dans « jamais au calendrier » : l’exclusion l’emporte.',
                'pt'      => 'Estas categorias (incluindo subcategorias) nunca entram no preenchimento automático. Títulos fixados ainda podem adicioná-las, exceto se o título também estiver em «nunca no calendário»: a exclusão prevalece.',
            ],
            'cfg_cal_max_per_day' => [
                'zh-Hans' => '每天目标部数',
                'zh-Hant' => '每天目標部數',
                'en'      => 'Daily target count',
                'ja'      => '1日あたりの目標本数', 'ko' => '하루 목표 편수',
                'de'      => 'Tagesziel (Titelanzahl)', 'es' => 'Objetivo diario de títulos',
                'fr'      => 'Objectif quotidien (nombre de titres)', 'pt' => 'Meta diária de títulos',
            ],
            'cfg_cal_max_per_day_tip' => [
                'zh-Hans' => '每天排期目标（钉+自动合计）。0=默认 12。池不足或间隔限制时可少于目标；剧/电影/综艺仍尽量各至少 3 部。',
                'zh-Hant' => '每天排期目標（釘+自動合計）。0=預設 12。池不足或間隔限制時可少於目標；劇/電影/綜藝仍盡量各至少 3 部。',
                'en'      => 'Daily schedule target (pins + auto combined). 0 = default 12. May fall short if the pool or spacing limits apply; still aim for ≥3 each in series/movie/variety.',
                'ja'      => '1日の編成目標（固定＋自動の合計）。0＝既定の 12。候補不足や間隔制限では目標未満になり得ます。ドラマ／映画／バラエティはできるだけ各 3 本以上。',
                'ko'      => '하루 편성 목표(고정+자동 합계). 0=기본 12. 풀 부족이나 간격 제한으로 목표보다 적을 수 있습니다. 드라마/영화/예능은 가능하면 각 3편 이상.',
                'de'      => 'Tagesziel der Planung (Pins + Auto zusammen). 0 = Standard 12. Bei knappem Pool oder Abstandsbeschränkung kann es darunter liegen; Serie/Film/Varieté möglichst je ≥3.',
                'es'      => 'Objetivo diario de programación (fijos + auto). 0 = 12 por defecto. Puede quedar por debajo si el pool o el espaciado lo limitan; serie/cine/variedades siguen apuntando a ≥3 cada uno.',
                'fr'      => 'Objectif quotidien de programmation (épinglés + auto). 0 = 12 par défaut. Peut être inférieur si le pool ou l’espacement le limitent ; séries/films/variétés visent encore ≥3 chacun.',
                'pt'      => 'Meta diária de programação (fixados + auto). 0 = padrão 12. Pode ficar abaixo se o pool ou o espaçamento limitarem; séries/filmes/variedades ainda miram ≥3 cada.',
            ],
            'cfg_cal_pins' => [
                'zh-Hans' => '强制置顶（钉日）',
                'zh-Hant' => '強制置頂（釘日）',
                'en'      => 'Forced pins (by day)',
                'ja'      => '強制ピン（日付）', 'ko' => '강제 고정(날짜)',
                'de'      => 'Erzwungene Fixierung (nach Tag)', 'es' => 'Títulos fijados (por día)',
                'fr'      => 'Titres épinglés (par jour)', 'pt' => 'Títulos fixados (por dia)',
            ],
            'cfg_cal_pins_tip' => [
                'zh-Hans' => '在下方先选日期、再点「选择影片」搜片名或 ID，可选填标签后点「添加到置顶列表」。系统会写成 YYYY-MM-DD#影片ID[#标签]，不必手拼。同周同片取最后一条；日期不在本周则本周忽略。保存后需重建才进前台。钉只影响仍属未来窗口的日期；已冻结的今天及过去日不因改钉而变。',
                'zh-Hant' => '先選日期、再選影片（可搜片名或 ID），可選標籤後加入列表。系統寫成 日期#影片ID；不必手拼。同週同片取最後一條。儲存後需重建。釘只影響仍屬未來窗口的日期；已凍結的今天及過去日不因改釘而變。',
                'en'      => 'Pick a date, then use the title picker (search name or id), optional label, then Add. Stored as date#vod_id[#label] — no hand-typing. Same week+vod keeps the last; rebuild after save. Pins only affect dates still in the future window; frozen today and past days do not change when pins are edited.',
                'ja'      => '下で日付を選び、「作品を選ぶ」で作品名か ID を検索し、必要ならラベルを入れて「固定リストに追加」を押します。保存形式は YYYY-MM-DD#作品ID[#ラベル] で、手入力は不要です。同じ週に同じ作品が複数あれば最後のものを使い、今週以外の日付は今週の構築では無視されます。保存後、再構築でサイトに反映されます。固定はまだ未来ウィンドウ内の日付にだけ効き、凍結済みの今日と過去日は固定を変えても変わりません。',
                'ko'      => '아래에서 날짜를 고르고 “작품 선택”으로 작품명이나 ID를 검색한 뒤, 필요하면 라벨을 넣고 “고정 목록에 추가”를 누르세요. YYYY-MM-DD#작품ID[#라벨] 형식으로 저장되므로 직접 입력할 필요가 없습니다. 같은 주에 같은 작품이 여러 개면 마지막 것을 쓰고, 이번 주가 아닌 날짜는 이번 주 빌드에서 무시됩니다. 저장 후 다시 빌드해야 사이트에 반영됩니다. 고정은 아직 미래 구간에 속한 날짜에만 영향을 주며, 동결된 오늘과 과거 날은 고정을 바꿔도 변하지 않습니다.',
                'de'      => 'Unten ein Datum wählen, über „Titel auswählen“ nach Name oder ID suchen, optional ein Label eingeben und „Zur Pin-Liste hinzufügen“ klicken. Gespeichert wird als YYYY-MM-DD#Video-ID[#Label] – kein Abtippen nötig. Gleicher Titel in derselben Woche: der letzte Eintrag gilt; Daten außerhalb der Woche werden für diese Woche ignoriert. Nach dem Speichern neu aufbauen. Pins wirken nur auf Tage, die noch im Zukunftsfenster liegen; eingefrorene Tage (heute und früher) ändern sich nicht, wenn Pins bearbeitet werden.',
                'es'      => 'Elige abajo una fecha, busca el título por nombre o ID con «Elegir título», añade una etiqueta si quieres y pulsa «Añadir a la lista fijada». Se guarda como YYYY-MM-DD#ID_vídeo[#etiqueta] sin escribirlo a mano. Si el mismo título aparece varias veces en una semana, vale el último; las fechas fuera de la semana se ignoran para esa semana. Tras guardar, reconstruye la semana. Los fijos solo afectan fechas que aún están en la ventana futura; los días congelados (hoy y pasados) no cambian al editar fijos.',
                'fr'      => 'Choisissez une date ci-dessous, cherchez le titre par nom ou ID avec « Choisir un titre », ajoutez une étiquette si besoin, puis « Ajouter aux épinglés ». Enregistré au format YYYY-MM-DD#ID_vidéo[#étiquette] sans saisie manuelle. Un même titre plusieurs fois dans la semaine : le dernier l’emporte ; les dates hors de la semaine sont ignorées pour cette semaine. Reconstruisez après l’enregistrement. Les épinglés n’affectent que les dates encore dans la fenêtre future ; les jours gelés (aujourd’hui et passés) ne changent pas si l’on modifie les épinglés.',
                'pt'      => 'Escolha uma data abaixo, procure o título por nome ou ID em «Escolher título», adicione um rótulo se quiser e clique em «Adicionar aos fixados». É salvo como YYYY-MM-DD#ID_vídeo[#rótulo] sem digitar à mão. O mesmo título várias vezes na semana: vale o último; datas fora da semana são ignoradas nessa semana. Reconstrua depois de salvar. Fixados só afetam datas ainda na janela futura; dias congelados (hoje e passados) não mudam ao editar fixados.',
            ],
            'cfg_cal_exclude_vod_ids' => [
                'zh-Hans' => '永不进周历的影片 ID',
                'zh-Hant' => '永不進週曆的影片 ID',
                'en'      => 'Vod IDs never on calendar',
                'ja'      => 'カレンダーに出さない作品ID', 'ko' => '캘린더에 넣지 않을 작품 ID',
                'de'      => 'Titel, die nie im Kalender erscheinen', 'es' => 'Títulos que nunca aparecen en el calendario',
                'fr'      => 'Titres jamais affichés au calendrier', 'pt' => 'Títulos que nunca aparecem no calendário',
            ],
            'cfg_cal_exclude_vod_ids_tip' => [
                'zh-Hans' => '点「选择影片」搜片名或 ID 多选加入；保存为纯数字 ID 列表。与「强制置顶」冲突时排除优先。',
                'zh-Hant' => '點選影片（可搜片名或 ID）多選加入；存成純數字 ID。與強制置頂衝突時排除優先。',
                'en'      => 'Use the title picker (search name or id, multi-select). Stored as numeric ids. Excludes win over forced pins.',
                'ja'      => '「作品を選ぶ」で作品名か ID を検索し、複数選んで追加します。数字の作品 ID の一覧として保存されます。「強制固定」と重なった場合は除外が優先です。',
                'ko'      => '“작품 선택”으로 작품명이나 ID를 검색해 여러 개를 골라 추가합니다. 숫자 작품 ID 목록으로 저장됩니다. “강제 고정”과 겹치면 제외가 우선합니다.',
                'de'      => 'Über „Titel auswählen“ nach Name oder ID suchen und mehrere hinzufügen. Gespeichert wird eine Liste numerischer Video-IDs. Bei Konflikt mit fixierten Titeln hat der Ausschluss Vorrang.',
                'es'      => 'Usa «Elegir título» para buscar por nombre o ID y añadir varios. Se guarda como lista de ID numéricos de vídeo. Si choca con un título fijado, la exclusión tiene prioridad.',
                'fr'      => 'Utilisez « Choisir des titres » pour chercher par nom ou ID et en ajouter plusieurs. Enregistré comme liste d’ID vidéo numériques. En cas de conflit avec un titre épinglé, l’exclusion l’emporte.',
                'pt'      => 'Use «Escolher títulos» para procurar por nome ou ID e adicionar vários. É salvo como lista de IDs numéricos de vídeo. Em conflito com um título fixado, a exclusão prevalece.',
            ],
            'cfg_cal_channels' => [
                'zh-Hans' => '追剧频道列（首页与追剧页共用）',
                'zh-Hant' => '追劇頻道列（首頁與追劇頁共用）',
                'en'      => 'Watch-calendar channel columns (home & updates)',
                'ja'      => 'カレンダーのチャンネル列（ホームと更新ページ共用）',
                'ko'      => '캘린더 채널 열(홈·업데이트 페이지 공용)',
                'de'      => 'Kalender-Kanalspalten (Startseite & Updates)',
                'es'      => 'Columnas de canal del calendario (inicio y actualizaciones)',
                'fr'      => 'Colonnes de chaînes du calendrier (accueil et mises à jour)',
                'pt'      => 'Colunas de canal do calendário (início e atualizações)',
            ],
            'cfg_cal_channels_tip' => [
                'zh-Hans' => '最多 4 列，可拖拽排序。每列填写显示名并多选分类；未选分类的列不展示。留空则用现网默认：剧/电影/综艺/热播。保存后刷新首页与 /updates 即可（无需重建周快照）。',
                'zh-Hant' => '最多 4 列，可拖曳排序。每列填寫顯示名並多選分類；未選分類的列不展示。留空則用現網預設：劇/電影/綜藝/熱播。儲存後重新整理首頁與 /updates 即可（無需重建週快照）。',
                'en'      => 'Up to 4 columns; drag to reorder. Each column needs a display name and one or more categories; columns with no categories are hidden. Leave empty for the live defaults: series/movie/variety/hits. After save, refresh home and /updates (no week rebuild).',
                'ja'      => '最大 4 列。ドラッグで並べ替え。各列に表示名と分類を指定；分類なしの列は非表示。空なら現行デフォルト（ドラマ/映画/バラエティ/人気）を使用。保存後はホームと /updates を再読み込み（週スナップショットの再構築は不要）。',
                'ko'      => '최대 4열, 드래그로 정렬. 각 열에 표시 이름과 분류를 지정하며 분류가 없으면 숨깁니다. 비우면 기본값(드라마/영화/예능/인기)을 씁니다. 저장 후 홈과 /updates만 새로고침하면 됩니다(주간 스냅샷 재빌드 불필요).',
                'de'      => 'Max. 4 Spalten, per Drag sortierbar. Pro Spalte Anzeigename und Kategorien; ohne Kategorie ausgeblendet. Leer = Live-Standard (Serie/Film/Variety/Hits). Nach dem Speichern Startseite und /updates neu laden (kein Wochen-Rebuild).',
                'es'      => 'Hasta 4 columnas; arrastra para ordenar. Cada una necesita nombre y categorías; sin categorías no se muestra. Vacío = valores en vivo (series/cine/variedades/éxitos). Tras guardar, recarga inicio y /updates (sin reconstruir la semana).',
                'fr'      => 'Jusqu’à 4 colonnes ; glisser pour réordonner. Nom + catégories par colonne ; sans catégories, masquée. Vide = défauts en ligne (séries/films/variétés/hits). Après enregistrement, rechargez l’accueil et /updates (pas de reconstruction de semaine).',
                'pt'      => 'Até 4 colunas; arraste para reordenar. Cada uma precisa de nome e categorias; sem categorias fica oculta. Vazio = padrões ao vivo (séries/filmes/variedades/hits). Após salvar, atualize início e /updates (sem reconstruir a semana).',
            ],
        ];

        return $map[$key] ?? ['zh-Hans' => $key, 'en' => $key];
    }
}
