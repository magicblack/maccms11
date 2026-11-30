/**
 * kanju 主题 · AI 搜索 / 对话（ai-chat.js）界面文案，九种语言。
 *
 * `app.js` 的 `MSG` 只有 zh-Hans / en，其余语言回落简体中文；AI 搜索结果区是整段 JS 拼出来的，
 * 拿不到服务端 `T.t()`，所以单独放一份九语字典，由 `layout/base.twig` 在 `ai-chat.js` 之前加载（都是 defer，按文档顺序执行）。
 *
 * 每个键的数组顺序固定为 LANGS；占位符 `{n}`/`{q}`/`{label}`/`{msg}` 由 ai-chat.js 的 `aisT()` 替换。
 * 新增文案时九种都要给真实译文（不要把英文粘进其它语言）。
 */
(function () {
    'use strict';

    var LANGS = ['zh-Hans', 'zh-Hant', 'en', 'ja', 'ko', 'de', 'es', 'fr', 'pt'];

    var T = {
        // —— 结果卡片与抽屉 ——
        found_n: ['找到 {n} 个相关结果', '找到 {n} 個相關結果', 'Found {n} related results', '関連する結果が {n} 件見つかりました', '관련 결과 {n}개를 찾았습니다', '{n} passende Ergebnisse gefunden', 'Se encontraron {n} resultados relacionados', '{n} résultats trouvés', '{n} resultados relacionados encontrados'],
        result_n: ['结果 {n}', '結果 {n}', 'Result {n}', '結果 {n}', '결과 {n}', 'Ergebnis {n}', 'Resultado {n}', 'Résultat {n}', 'Resultado {n}'],
        kind_series: ['剧集', '劇集', 'Series', 'ドラマ', '시리즈', 'Serie', 'Serie', 'Série', 'Série'],
        kind_title: ['影片', '影片', 'Title', '作品', '작품', 'Titel', 'Título', 'Titre', 'Título'],
        none: ['暂无', '暫無', 'None', 'なし', '없음', 'Keine Angabe', 'Sin datos', 'Aucun', 'Nenhum'],
        no_tags: ['暂无标签', '暫無標籤', 'No tags', 'タグなし', '태그 없음', 'Keine Tags', 'Sin etiquetas', 'Aucun tag', 'Sem tags'],
        no_blurb: ['暂无简介', '暫無簡介', 'No synopsis', 'あらすじはありません', '줄거리 없음', 'Keine Beschreibung', 'Sin sinopsis', 'Pas de synopsis', 'Sem sinopse'],
        ep_n: ['第{n}集', '第{n}集', 'Ep. {n}', '第{n}話', '{n}화', 'Folge {n}', 'Ep. {n}', 'Ép. {n}', 'Ep. {n}'],
        ep_count: ['{n} 集', '{n} 集', '{n} eps', '全{n}話', '{n}화', '{n} Folgen', '{n} ep.', '{n} ép.', '{n} ep.'],
        line_n: ['线路{n}', '線路{n}', 'Source {n}', 'ソース{n}', '소스 {n}', 'Quelle {n}', 'Fuente {n}', 'Source {n}', 'Fonte {n}'],
        feature: ['正片', '正片', 'Full', '本編', '본편', 'Hauptfilm', 'Completa', 'Intégral', 'Completo'],
        detail: ['详情', '詳情', 'Details', '詳細', '상세', 'Details', 'Detalles', 'Détails', 'Detalhes'],
        list_sep: ['、', '、', ', ', '、', ', ', ', ', ', ', ', ', ', '],
        updated_to: ['更新至{n}', '更新至{n}', 'Up to {n}', '{n}まで更新', '{n}까지 업데이트', 'Bis {n}', 'Hasta {n}', 'Jusqu’à {n}', 'Até {n}'],
        douban: ['豆瓣 {n}', '豆瓣 {n}', 'Douban {n}', 'Douban {n}', '더우반 {n}', 'Douban {n}', 'Douban {n}', 'Douban {n}', 'Douban {n}'],
        versions: ['版本', '版本', 'Versions', 'バージョン', '버전', 'Versionen', 'Versiones', 'Versions', 'Versões'],
        playlist: ['片单', '片單', 'Playlist', 'プレイリスト', '재생목록', 'Liste', 'Lista', 'Liste', 'Lista'],
        play: ['播放', '播放', 'Play', '再生', '재생', 'Abspielen', 'Reproducir', 'Lire', 'Reproduzir'],

        // —— 范围 / 档位 ——
        scope_all: ['综合', '綜合', 'All', 'すべて', '전체', 'Alle', 'Todo', 'Tout', 'Tudo'],
        scope_title: ['片名', '片名', 'Titles', 'タイトル', '제목', 'Titel', 'Títulos', 'Titres', 'Títulos'],
        scope_cast: ['演员/导演', '演員/導演', 'Cast/Director', 'キャスト/監督', '출연/감독', 'Besetzung/Regie', 'Reparto/Dirección', 'Casting/Réalisation', 'Elenco/Direção'],
        mode_quick: ['快速', '快速', 'Fast', '高速', '빠른', 'Schnell', 'Rápido', 'Rapide', 'Rápido'],
        mode_smart: ['智能', '智能', 'Smart', 'スマート', '스마트', 'Smart', 'Inteligente', 'Intelligent', 'Inteligente'],

        // —— 结果摘要 ——
        vod_empty_try: ['未找到与「{q}」相关的影片，换个词试试。', '未找到與「{q}」相關的影片，換個詞試試。', 'No titles matched “{q}”. Try another word.', '「{q}」に関連する作品は見つかりませんでした。別の言葉で試してください。', '“{q}”와(과) 관련된 작품이 없습니다. 다른 단어로 시도해 보세요.', 'Keine Titel zu „{q}“ gefunden. Versuche ein anderes Wort.', 'No hay títulos para «{q}». Prueba con otra palabra.', 'Aucun titre pour « {q} ». Essayez un autre mot.', 'Nenhum título para “{q}”. Tente outra palavra.'],
        vod_found: ['{label} 找到了 {n} 个与「{q}」相关的可看结果。', '{label} 找到了 {n} 個與「{q}」相關的可看結果。', '{label}: found {n} watchable results for “{q}”.', '{label}：「{q}」に関連する視聴可能な結果が {n} 件見つかりました。', '{label}: “{q}” 관련 시청 가능한 결과 {n}개를 찾았습니다.', '{label}: {n} abspielbare Ergebnisse zu „{q}“ gefunden.', '{label}: {n} resultados disponibles para «{q}».', '{label} : {n} résultats disponibles pour « {q} ».', '{label}: {n} resultados disponíveis para “{q}”.'],
        demo_found: ['找到了与「{q}」相关的结果（本地演示）。', '找到了與「{q}」相關的結果（本地示範）。', 'Results for “{q}” (local demo).', '「{q}」に関連する結果（ローカルデモ）。', '“{q}” 관련 결과(로컬 데모).', 'Ergebnisse zu „{q}“ (lokale Demo).', 'Resultados para «{q}» (demo local).', 'Résultats pour « {q} » (démo locale).', 'Resultados para “{q}” (demo local).'],
        sum_found: ['找到 {n} 个与「{q}」相关的可看结果', '找到 {n} 個與「{q}」相關的可看結果', 'Found {n} watchable results for “{q}”', '「{q}」に関連する視聴可能な結果が {n} 件', '“{q}” 관련 시청 가능한 결과 {n}개', '{n} abspielbare Ergebnisse zu „{q}“', '{n} resultados disponibles para «{q}»', '{n} résultats disponibles pour « {q} »', '{n} resultados disponíveis para “{q}”'],
        state_ready: ['挑好了', '挑好了', 'Picked', '選びました', '골랐어요', 'Ausgewählt', 'Listo', 'Sélection prête', 'Pronto'],
        state_ready_sub: ['这组已挑好', '這組已挑好', 'Here is your selection', 'おすすめを用意しました', '추천 목록이 준비됐어요', 'Deine Auswahl ist bereit', 'Tu selección está lista', 'Votre sélection est prête', 'Sua seleção está pronta'],
        recommend: ['推荐', '推薦', 'Recommended', 'おすすめ', '추천', 'Empfohlen', 'Recomendado', 'Recommandé', 'Recomendado'],
        latest: ['最新', '最新', 'Latest', '最新', '최신', 'Neueste', 'Recientes', 'Récents', 'Recentes'],
        all: ['全部', '全部', 'All', 'すべて', '전체', 'Alle', 'Todos', 'Tous', 'Todos'],
        root_movie: ['电影', '電影', 'Movies', '映画', '영화', 'Filme', 'Películas', 'Films', 'Filmes'],
        root_tv: ['电视剧', '電視劇', 'TV series', 'テレビドラマ', 'TV 드라마', 'Serien', 'Series', 'Séries', 'Séries'],
        root_variety: ['综艺', '綜藝', 'Variety', 'バラエティ', '예능', 'Shows', 'Variedades', 'Divertissement', 'Variedades'],
        filter_aria: ['筛选', '篩選', 'Filters', '絞り込み', '필터', 'Filter', 'Filtros', 'Filtres', 'Filtros'],
        more: ['查看更多', '查看更多', 'More', 'もっと見る', '더 보기', 'Mehr', 'Ver más', 'Voir plus', 'Ver mais'],
        no_options: ['暂无选项', '暫無選項', 'No options', '選択肢なし', '옵션 없음', 'Keine Optionen', 'Sin opciones', 'Aucune option', 'Sem opções'],
        sub_count: ['已整理 {n} 个相关版本', '已整理 {n} 個相關版本', '{n} related versions', '関連バージョン {n} 件', '관련 버전 {n}개', '{n} passende Versionen', '{n} versiones relacionadas', '{n} versions associées', '{n} versões relacionadas'],
        results_title: ['相关结果', '相關結果', 'Results', '関連する結果', '관련 결과', 'Ergebnisse', 'Resultados', 'Résultats', 'Resultados'],
        results_about: ['(约{n})', '(約{n})', '(~{n})', '(約{n}件)', '(약 {n}개)', '(ca. {n})', '(~{n})', '(~{n})', '(~{n})'],
        from_site: ['结果来自站内影片', '結果來自站內影片', 'From this site’s library', 'このサイトの作品から', '이 사이트의 작품에서', 'Aus der Bibliothek dieser Seite', 'De la biblioteca del sitio', 'Issus du catalogue du site', 'Do catálogo do site'],
        demo_data: ['演示数据', '示範資料', 'Demo data', 'デモデータ', '데모 데이터', 'Demodaten', 'Datos de demostración', 'Données de démo', 'Dados de demonstração'],
        demo_note: ['AI 服务暂不可用，以下为演示结果', 'AI 服務暫不可用，以下為示範結果', 'AI service is unavailable. Showing demo results.', 'AI サービスは利用できません。デモ結果を表示しています。', 'AI 서비스를 사용할 수 없어 데모 결과를 표시합니다.', 'KI-Dienst nicht verfügbar. Demo-Ergebnisse werden angezeigt.', 'El servicio de IA no está disponible. Se muestran resultados de demostración.', 'Service IA indisponible. Résultats de démo affichés.', 'Serviço de IA indisponível. Mostrando resultados de demonstração.'],
        collapse: ['点击收起', '點擊收起', 'Collapse', '折りたたむ', '접기', 'Einklappen', 'Contraer', 'Réduire', 'Recolher'],
        expand: ['点击展开', '點擊展開', 'Expand', '展開する', '펼치기', 'Ausklappen', 'Expandir', 'Développer', 'Expandir'],

        // —— 换个方式 / 评价 ——
        alt_aria: ['换个方式查找', '換個方式查找', 'Search another way', '別の方法で探す', '다른 방법으로 찾기', 'Anders suchen', 'Buscar de otra forma', 'Chercher autrement', 'Buscar de outra forma'],
        alt_title_empty: ['换个方式再找找', '換個方式再找找', 'Try searching another way', '別の方法で探してみましょう', '다른 방법으로 다시 찾아보세요', 'Versuche es anders', 'Prueba a buscar de otra forma', 'Essayez de chercher autrement', 'Tente buscar de outra forma'],
        alt_ai_desc_empty: ['切换智能档，继续用 AI 搜', '切換智能檔，繼續用 AI 搜', 'Switch to Smart and keep searching with AI', 'スマートに切り替えて AI で検索を続ける', '스마트 모드로 바꿔 AI로 계속 검색', 'Zu Smart wechseln und mit KI weitersuchen', 'Cambia a Inteligente y sigue buscando con IA', 'Passez en mode Intelligent et continuez avec l’IA', 'Mude para Inteligente e continue com IA'],
        alt_ai_desc: ['沿用当前范围，继续用 AI 搜', '沿用目前範圍，繼續用 AI 搜', 'Keep the current scope and search with AI', '今の範囲のまま AI で検索を続ける', '현재 범위로 AI 검색 계속', 'Aktuellen Bereich beibehalten und mit KI suchen', 'Mantén el alcance actual y busca con IA', 'Gardez la portée actuelle et cherchez avec l’IA', 'Mantenha o escopo atual e busque com IA'],
        rate_q: ['这次结果怎么样？', '這次結果怎麼樣？', 'How were these results?', '今回の結果はいかがでしたか？', '이번 결과는 어땠나요?', 'Wie waren die Ergebnisse?', '¿Qué te parecieron los resultados?', 'Ces résultats vous conviennent-ils ?', 'O que achou dos resultados?'],
        rate_feedback: ['问题反馈', '問題回饋', 'Report a problem', '問題を報告', '문제 신고', 'Problem melden', 'Informar de un problema', 'Signaler un problème', 'Relatar um problema'],
        rate_share: ['分享', '分享', 'Share', '共有', '공유', 'Teilen', 'Compartir', 'Partager', 'Compartilhar'],

        // —— 对话状态 / 提示 ——
        no_content: ['（没有可展示的内容）', '（沒有可顯示的內容）', '(Nothing to show)', '（表示できる内容がありません）', '(표시할 내용이 없습니다)', '(Nichts anzuzeigen)', '(Nada que mostrar)', '(Rien à afficher)', '(Nada para mostrar)'],
        toast_ai_unavailable: ['AI 搜索暂不可用，以下为片库搜索结果', 'AI 搜尋暫不可用，以下為片庫搜尋結果', 'AI search is unavailable. Showing library search results.', 'AI 検索は利用できません。ライブラリの検索結果を表示しています。', 'AI 검색을 사용할 수 없어 라이브러리 검색 결과를 표시합니다.', 'KI-Suche nicht verfügbar. Ergebnisse der Bibliothekssuche werden angezeigt.', 'La búsqueda con IA no está disponible. Se muestran resultados de la biblioteca.', 'Recherche IA indisponible. Résultats du catalogue affichés.', 'Busca com IA indisponível. Mostrando resultados do catálogo.'],
        toast_login_history: ['请先登录后再使用 AI 会话记录', '請先登入後再使用 AI 對話紀錄', 'Sign in to keep AI chat history', 'AI 会話履歴を使うにはログインしてください', 'AI 대화 기록을 쓰려면 로그인하세요', 'Melde dich an, um den KI-Chatverlauf zu nutzen', 'Inicia sesión para usar el historial de chats de IA', 'Connectez-vous pour utiliser l’historique des chats IA', 'Entre para usar o histórico de conversas com IA'],
        login_gate: ['登录后即可使用 AI 搜索', '登入後即可使用 AI 搜尋', 'Sign in to use AI search', 'AI 検索を使うにはログインしてください', 'AI 검색을 사용하려면 로그인하세요', 'Melde dich an, um die KI-Suche zu nutzen', 'Inicia sesión para usar la búsqueda con IA', 'Connectez-vous pour utiliser la recherche IA', 'Entre para usar a busca com IA'],
        login_go: ['登录', '登入', 'Sign in', 'ログイン', '로그인', 'Anmelden', 'Iniciar sesión', 'Se connecter', 'Entrar'],
        reply_failed: ['回复失败：{msg}', '回覆失敗：{msg}', 'Reply failed: {msg}', '返信に失敗しました：{msg}', '응답 실패: {msg}', 'Antwort fehlgeschlagen: {msg}', 'Error en la respuesta: {msg}', 'Échec de la réponse : {msg}', 'Falha na resposta: {msg}'],
        retry: ['重试', '重試', 'Retry', '再試行', '다시 시도', 'Erneut versuchen', 'Reintentar', 'Réessayer', 'Tentar novamente'],
        chat_empty: ['还没有消息', '還沒有訊息', 'No messages yet', 'まだメッセージはありません', '아직 메시지가 없습니다', 'Noch keine Nachrichten', 'Aún no hay mensajes', 'Aucun message pour l’instant', 'Ainda não há mensagens'],

        // —— 小窗播放 ——
        pip_loading: ['正在加载播放器…', '正在載入播放器…', 'Loading player…', 'プレーヤーを読み込み中…', '플레이어 불러오는 중…', 'Player wird geladen…', 'Cargando reproductor…', 'Chargement du lecteur…', 'Carregando player…'],
        pip_fetching: ['正在获取播放地址…', '正在取得播放位址…', 'Getting stream…', '再生アドレスを取得中…', '재생 주소 가져오는 중…', 'Stream wird abgerufen…', 'Obteniendo la transmisión…', 'Récupération du flux…', 'Obtendo o stream…'],
        pip_unavailable: ['暂时无法播放，请点「播放详情」进入完整页', '暫時無法播放，請點「播放詳情」進入完整頁', 'Can’t play here right now. Open “Play details” for the full page.', 'ここでは再生できません。「再生詳細」から全画面ページを開いてください。', '지금은 여기서 재생할 수 없습니다. “재생 상세”에서 전체 페이지를 여세요.', 'Hier gerade nicht abspielbar. Öffne „Wiedergabedetails“ für die ganze Seite.', 'No se puede reproducir aquí. Abre «Detalles de reproducción» para ver la página completa.', 'Lecture impossible ici. Ouvrez « Détails de lecture » pour la page complète.', 'Não é possível reproduzir aqui. Abra “Detalhes de reprodução” para a página completa.'],

        // —— 原 app.js MSG 里 ai-chat.js 用到的键（那边只有中英，这里补齐九种） ——
        ais_empty_desc: ['可以换个关键词，或试试智能搜索、按片名/演员查找。', '可以換個關鍵詞，或試試智能搜尋、按片名/演員查找。', 'Try another keyword, smart search, or search by title/cast.', '別のキーワードやスマート検索、タイトル/キャストでの検索をお試しください。', '다른 키워드나 스마트 검색, 제목/출연진 검색을 시도해 보세요.', 'Versuche ein anderes Stichwort, die Smart-Suche oder die Suche nach Titel/Besetzung.', 'Prueba otra palabra clave, la búsqueda inteligente o busca por título/reparto.', 'Essayez un autre mot-clé, la recherche intelligente ou par titre/casting.', 'Tente outra palavra-chave, a busca inteligente ou por título/elenco.'],
        ais_empty_desc_down: ['请稍后再试，或换个方式查找。', '請稍後再試，或換個方式查找。', 'Please try again later, or search another way.', '時間をおいて再度お試しいただくか、別の方法で探してください。', '잠시 후 다시 시도하거나 다른 방법으로 찾아보세요.', 'Bitte später erneut versuchen oder anders suchen.', 'Inténtalo más tarde o busca de otra forma.', 'Réessayez plus tard ou cherchez autrement.', 'Tente mais tarde ou busque de outra forma.'],
        ais_empty_state: ['未找到', '未找到', 'No results', '見つかりません', '결과 없음', 'Keine Ergebnisse', 'Sin resultados', 'Aucun résultat', 'Sem resultados'],
        ais_empty_state_down: ['暂时不可用', '暫時不可用', 'Unavailable', '一時的に利用できません', '일시적으로 사용할 수 없음', 'Nicht verfügbar', 'No disponible', 'Indisponible', 'Indisponível'],
        ais_empty_sub: ['没有匹配结果', '沒有符合結果', 'Nothing matched', '一致する結果がありません', '일치하는 결과 없음', 'Keine Treffer', 'Ninguna coincidencia', 'Aucune correspondance', 'Nada encontrado'],
        ais_empty_sub_down: ['片库暂不可用', '片庫暫不可用', 'Catalog down', 'ライブラリ停止中', '라이브러리 중단', 'Katalog nicht erreichbar', 'Catálogo caído', 'Catalogue indisponible', 'Catálogo fora do ar'],
        ais_empty_sum: ['未找到与「{q}」相关的影片', '未找到與「{q}」相關的影片', 'No titles matched “{q}”', '「{q}」に関連する作品は見つかりませんでした', '“{q}” 관련 작품이 없습니다', 'Keine Titel zu „{q}“', 'No hay títulos para «{q}»', 'Aucun titre pour « {q} »', 'Nenhum título para “{q}”'],
        ais_empty_sum_plain: ['未找到相关影片', '未找到相關影片', 'No matching titles', '関連する作品は見つかりませんでした', '관련 작품이 없습니다', 'Keine passenden Titel', 'No hay títulos coincidentes', 'Aucun titre correspondant', 'Nenhum título correspondente'],
        ais_empty_title: ['没有找到相关影片', '沒有找到相關影片', 'No matching titles', '関連する作品が見つかりません', '관련 작품을 찾지 못했습니다', 'Keine passenden Titel gefunden', 'No se encontraron títulos', 'Aucun titre trouvé', 'Nenhum título encontrado'],
        ais_empty_title_down: ['片库暂时不可用', '片庫暫時不可用', 'Catalog temporarily unavailable', 'ライブラリは一時的に利用できません', '라이브러리를 일시적으로 사용할 수 없습니다', 'Katalog vorübergehend nicht verfügbar', 'Catálogo no disponible temporalmente', 'Catalogue temporairement indisponible', 'Catálogo temporariamente indisponível'],
        cmenu_img_alt_ai: ['AI 智能搜索', 'AI 智能搜尋', 'AI smart search', 'AI スマート検索', 'AI 스마트 검색', 'KI-Smart-Suche', 'Búsqueda inteligente con IA', 'Recherche intelligente IA', 'Busca inteligente com IA'],
        cmenu_img_alt_ai_desc: ['沿用当前范围，连续理解上下文并扩大召回', '沿用目前範圍，連續理解上下文並擴大召回', 'Keep current scope and expand recall with context', '今の範囲のまま文脈を踏まえて候補を広げる', '현재 범위를 유지하고 문맥으로 검색 범위를 넓힘', 'Bereich beibehalten und mit Kontext mehr finden', 'Mantén el alcance y amplía resultados con contexto', 'Garder la portée et élargir avec le contexte', 'Manter o escopo e ampliar com o contexto'],
        img_alt_cast_card: ['按演员/导演查找', '按演員/導演查找', 'Search by cast/director', 'キャスト/監督で探す', '출연/감독으로 찾기', 'Nach Besetzung/Regie suchen', 'Buscar por reparto/dirección', 'Chercher par casting/réalisation', 'Buscar por elenco/direção'],
        img_alt_cast_desc: ['适合人名和拼音首字母', '適合人名和拼音首字母', 'Names and pinyin initials', '人名やピンイン頭文字に', '인명과 병음 이니셜에 적합', 'Für Namen und Pinyin-Initialen', 'Para nombres e iniciales pinyin', 'Pour les noms et initiales pinyin', 'Para nomes e iniciais pinyin'],
        img_alt_title: ['结果不满意？试试换个方式。', '結果不滿意？試試換個方式。', 'Not happy with the result? Try another way.', '結果に満足できませんか？別の方法をお試しください。', '결과가 마음에 들지 않나요? 다른 방법을 시도해 보세요.', 'Nicht zufrieden? Versuche es anders.', '¿No te convence? Prueba de otra forma.', 'Pas satisfait ? Essayez autrement.', 'Não gostou? Tente de outra forma.'],
        img_alt_title_card: ['按片名/别名查找', '按片名/別名查找', 'Search by title/alias', 'タイトル/別名で探す', '제목/별칭으로 찾기', 'Nach Titel/Alias suchen', 'Buscar por título/alias', 'Chercher par titre/alias', 'Buscar por título/alias'],
        img_alt_title_desc: ['适合输入准确片名或别名', '適合輸入準確片名或別名', 'Best for exact titles or aliases', '正確なタイトルや別名に', '정확한 제목이나 별칭에 적합', 'Für genaue Titel oder Aliasse', 'Para títulos o alias exactos', 'Pour des titres ou alias exacts', 'Para títulos ou alias exatos'],
        img_busy: ['已有生图任务进行中，请稍后再试', '已有生圖任務進行中，請稍後再試', 'An image job is already running', '画像生成が進行中です。しばらくしてからお試しください', '이미지 생성 작업이 이미 진행 중입니다', 'Es läuft bereits eine Bildgenerierung', 'Ya hay una imagen en proceso', 'Une génération d’image est déjà en cours', 'Já há uma imagem sendo gerada'],
        img_desc_fail: ['生成失败，请稍后重试', '產生失敗，請稍後重試', 'Generation failed. Try again later.', '生成に失敗しました。後でもう一度お試しください。', '생성에 실패했습니다. 나중에 다시 시도하세요.', 'Generierung fehlgeschlagen. Später erneut versuchen.', 'Error al generar. Inténtalo más tarde.', 'Échec de la génération. Réessayez plus tard.', 'Falha ao gerar. Tente mais tarde.'],
        img_desc_ok: ['图片已生成', '圖片已產生', 'Image ready', '画像ができました', '이미지가 생성되었습니다', 'Bild fertig', 'Imagen lista', 'Image prête', 'Imagem pronta'],
        img_desc_queued: ['任务已进入队列', '任務已進入佇列', 'Task entered the queue', 'タスクはキューに入りました', '작업이 대기열에 들어갔습니다', 'Aufgabe ist in der Warteschlange', 'La tarea está en cola', 'Tâche en file d’attente', 'Tarefa na fila'],
        img_desc_running: ['图片服务正在生成', '圖片服務正在產生', 'Image service is working', '画像を生成しています', '이미지를 생성하는 중입니다', 'Bild wird erstellt', 'Generando la imagen', 'Image en cours de création', 'Gerando a imagem'],
        img_eta: ['预计约 2 分钟', '預計約 2 分鐘', 'About 2 minutes', '約2分', '약 2분', 'Etwa 2 Minuten', 'Unos 2 minutos', 'Environ 2 minutes', 'Cerca de 2 minutos'],
        img_quota: ['今日生图额度已用完', '今日生圖額度已用完', 'Daily image quota used up', '本日の画像生成枠を使い切りました', '오늘 이미지 생성 한도를 모두 사용했습니다', 'Tageskontingent für Bilder aufgebraucht', 'Cupo diario de imágenes agotado', 'Quota d’images du jour épuisé', 'Cota diária de imagens esgotada'],
        img_ready_main: ['挑好了', '挑好了', 'Ready', '準備できました', '준비됐어요', 'Bereit', 'Listo', 'Prêt', 'Pronto'],
        img_ready_sub: ['生成入口已准备', '產生入口已準備', 'Generation entry prepared', '生成の準備ができました', '생성 준비가 끝났습니다', 'Generierung vorbereitet', 'Generación preparada', 'Génération prête', 'Geração preparada'],
        img_st_fail: ['生成失败', '產生失敗', 'Failed', '失敗しました', '실패', 'Fehlgeschlagen', 'Error', 'Échec', 'Falhou'],
        img_st_ok: ['图片已生成', '圖片已產生', 'Image ready', '画像ができました', '이미지 생성 완료', 'Bild fertig', 'Imagen lista', 'Image prête', 'Imagem pronta'],
        img_st_queued: ['排队中', '排隊中', 'Queued', '待機中', '대기 중', 'In Warteschlange', 'En cola', 'En attente', 'Na fila'],
        img_st_running: ['生成中', '產生中', 'Generating', '生成中', '생성 중', 'Wird erstellt', 'Generando', 'Création…', 'Gerando'],
        img_timeout: ['等待超时，请稍后重试', '等待逾時，請稍後重試', 'Timed out. Please retry later', 'タイムアウトしました。後でもう一度お試しください', '시간이 초과되었습니다. 나중에 다시 시도하세요', 'Zeitüberschreitung. Bitte später erneut versuchen', 'Tiempo agotado. Inténtalo más tarde', 'Délai dépassé. Réessayez plus tard', 'Tempo esgotado. Tente mais tarde'],
        msg_retry: ['重新获取', '重新取得', 'Regenerate', '再生成', '다시 생성', 'Neu erzeugen', 'Regenerar', 'Régénérer', 'Gerar novamente'],
        watch_feedback: ['反馈', '回饋', 'Feedback', 'フィードバック', '피드백', 'Feedback', 'Comentarios', 'Avis', 'Feedback'],
        rail_share: ['分享', '分享', 'Share', '共有', '공유', 'Teilen', 'Compartir', 'Partager', 'Compartilhar'],
        msg_helpful: ['有帮助', '有幫助', 'Helpful', '役に立った', '도움이 됐어요', 'Hilfreich', 'Útil', 'Utile', 'Útil'],
        share_link_ok: ['链接已复制', '連結已複製', 'Link copied', 'リンクをコピーしました', '링크가 복사되었습니다', 'Link kopiert', 'Enlace copiado', 'Lien copié', 'Link copiado'],
        toast_feedback_ok: ['已提交反馈（本地，不落库）', '已提交回饋（本機，不寫入資料庫）', 'Feedback sent (local, not saved)', 'フィードバックを送信しました（ローカルのみ、保存されません）', '피드백을 보냈습니다(로컬, 저장되지 않음)', 'Feedback gesendet (lokal, nicht gespeichert)', 'Comentario enviado (local, no se guarda)', 'Avis envoyé (local, non enregistré)', 'Feedback enviado (local, não salvo)'],
        toast_img: ['请先登录后再用 AI 生图', '請先登入後再用 AI 生圖', 'Sign in to use AI image', 'AI 画像生成を使うにはログインしてください', 'AI 이미지 생성을 쓰려면 로그인하세요', 'Melde dich an, um KI-Bilder zu nutzen', 'Inicia sesión para usar imágenes con IA', 'Connectez-vous pour utiliser l’image IA', 'Entre para usar imagem com IA'],
        toast_img_off: ['AI 生图未开启', 'AI 生圖未開啟', 'AI image is disabled', 'AI 画像生成は無効です', 'AI 이미지 생성이 꺼져 있습니다', 'KI-Bilder sind deaktiviert', 'Las imágenes con IA están desactivadas', 'L’image IA est désactivée', 'Imagem com IA desativada']
    };

    var dict = {};
    Object.keys(T).forEach(function (key) {
        var row = {};
        for (var i = 0; i < LANGS.length; i++) row[LANGS[i]] = T[key][i];
        dict[key] = row;
    });

    window.__kanjuAisLangs = LANGS;
    window.__kanjuAisI18n = dict;
}());
