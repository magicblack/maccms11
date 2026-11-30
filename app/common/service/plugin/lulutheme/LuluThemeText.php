<?php

declare(strict_types=1);

namespace app\common\service\plugin\lulutheme;

/**
 * lulutheme 配套文案（configFields label/help + 专页 UI；九语）。
 */
final class LuluThemeText
{
    /** @var list<string> */
    private const LANGS = ['zh-Hans', 'zh-Hant', 'en', 'ja', 'ko', 'de', 'fr', 'es', 'pt'];

    /**
     * @return array<string, string>
     */
    public static function all(string $key): array
    {
        $row = self::map()[$key] ?? null;
        if ($row === null) {
            $fallback = [];
            foreach (self::LANGS as $lang) {
                $fallback[$lang] = $key;
            }

            return $fallback;
        }

        // 兼容旧调用方只读 zh-Hans/en：缺语种回落 en → zh-Hans → key
        $out = [];
        foreach (self::LANGS as $lang) {
            $out[$lang] = (string) ($row[$lang] ?? $row['en'] ?? $row['zh-Hans'] ?? $key);
        }

        return $out;
    }

    public static function t(string $key, string $lang = 'zh-Hans'): string
    {
        $all = self::all($key);
        if (isset($all[$lang]) && $all[$lang] !== '') {
            return $all[$lang];
        }

        return $all['en'] !== '' ? $all['en'] : ($all['zh-Hans'] ?? $key);
    }

    /**
     * @return array<string, array<string, string>>
     */
    private static function map(): array
    {
        /** @var array<string, array<string, string>>|null $map */
        static $map = null;
        if ($map !== null) {
            return $map;
        }

        $map = [
            'cfg_series_type_id'                => ['zh-Hans' => '剧集页分类', 'zh-Hant' => '劇集頁分類', 'en' => 'Series page category', 'ja' => 'シリーズページの分類', 'ko' => '시리즈 페이지 분류', 'de' => 'Serien-Seitenkategorie', 'fr' => 'Catégorie page séries', 'es' => 'Categoría de series', 'pt' => 'Categoria da página de séries'],
            'cfg_series_type_id_tip'            => ['zh-Hans' => '「/series」列表过滤；0=不过滤。与首页「剧集」分区可分开配', 'zh-Hant' => '「/series」列表過濾；0=不過濾。與首頁「劇集」分區可分開配', 'en' => 'Filter for /series; 0 = no filter. Independent from home series strip', 'ja' => '/series の絞り込み。0=なし。ホームのシリーズ枠とは別設定可', 'ko' => '/series 필터; 0=필터 없음. 홈 시리즈와 별도 설정 가능', 'de' => 'Filter für /series; 0 = kein Filter. Unabhängig vom Home-Streifen', 'fr' => 'Filtre /series ; 0 = aucun. Indépendant de l’accueil', 'es' => 'Filtro de /series; 0 = sin filtro. Independiente del inicio', 'pt' => 'Filtro de /series; 0 = sem filtro. Independente da home'],
            'cfg_short_drama_type_id'           => ['zh-Hans' => '短视频/短剧分类', 'zh-Hant' => '短視頻/短劇分類', 'en' => 'Shorts / short-drama category', 'ja' => 'ショート／短編ドラマ分類', 'ko' => '숏폼/단편 드라마 분류', 'de' => 'Shorts-/Kurzdrama-Kategorie', 'fr' => 'Catégorie shorts / courts', 'es' => 'Categoría de shorts / dramas cortos', 'pt' => 'Categoria de shorts / dramas curtos'],
            'cfg_short_drama_type_id_tip'       => ['zh-Hans' => '首页「短视频精选」取片；0 则按名称「短剧」「短视频」回落', 'zh-Hant' => '首頁「短視頻精選」取片；0 則按名稱「短劇」「短視頻」回落', 'en' => 'Home shorts strip; 0 falls back to type named 短剧/短视频', 'ja' => 'ホームのショート枠。0 は「短剧」「短视频」名にフォールバック', 'ko' => '홈 숏폼 영역; 0이면 이름 「短剧/短视频」으로 폴백', 'de' => 'Home-Shorts; 0 fällt auf Typ 短剧/短视频 zurück', 'fr' => 'Bande shorts ; 0 = repli sur 短剧/短视频', 'es' => 'Franja shorts; 0 usa tipos 短剧/短视频', 'pt' => 'Faixa de shorts; 0 usa tipos 短剧/短视频'],
            'cfg_sec_series_type_id'            => ['zh-Hans' => '首页·剧集分类', 'zh-Hant' => '首頁·劇集分類', 'en' => 'Home series category', 'ja' => 'ホーム・シリーズ分類', 'ko' => '홈·시리즈 분류', 'de' => 'Home-Serienkategorie', 'fr' => 'Catégorie séries (accueil)', 'es' => 'Categoría de series (inicio)', 'pt' => 'Categoria de séries (home)'],
            'cfg_sec_series_type_id_tip'        => ['zh-Hans' => '留空则用名为「连续剧」「电视剧」「剧集」的顶级视频分类', 'zh-Hant' => '留空則用名為「連續劇」「電視劇」「劇集」的頂級視頻分類', 'en' => 'Empty uses top-level type 连续剧/电视剧/剧集', 'ja' => '空なら「连续剧／电视剧／剧集」のトップ分類', 'ko' => '비우면 「连续剧/电视剧/剧集」 최상위 분류', 'de' => 'Leer = Top-Typ 连续剧/电视剧/剧集', 'fr' => 'Vide = type racine 连续剧/电视剧/剧集', 'es' => 'Vacío = tipo raíz 连续剧/电视剧/剧集', 'pt' => 'Vazio = tipo raiz 连续剧/电视剧/剧集'],
            'cfg_sec_series_title'              => ['zh-Hans' => '首页·剧集标题', 'zh-Hant' => '首頁·劇集標題', 'en' => 'Home series title', 'ja' => 'ホーム・シリーズ見出し', 'ko' => '홈·시리즈 제목', 'de' => 'Home-Serientitel', 'fr' => 'Titre séries (accueil)', 'es' => 'Título de series (inicio)', 'pt' => 'Título de séries (home)'],
            'cfg_sec_series_title_tip'          => ['zh-Hans' => '空则用主题 i18n', 'zh-Hant' => '空則用主題 i18n', 'en' => 'Empty falls back to theme i18n', 'ja' => '空ならテーマ i18n', 'ko' => '비우면 테마 i18n', 'de' => 'Leer = Theme-i18n', 'fr' => 'Vide = i18n du thème', 'es' => 'Vacío = i18n del tema', 'pt' => 'Vazio = i18n do tema'],
            'cfg_sec_playing_type_id'           => ['zh-Hans' => '首页·正在热播分类', 'zh-Hant' => '首頁·正在熱播分類', 'en' => 'Home playing category', 'ja' => 'ホーム・急上昇分類', 'ko' => '홈·인기 재생 분류', 'de' => 'Home-Now-Playing-Kategorie', 'fr' => 'Catégorie en cours (accueil)', 'es' => 'Categoría en reproducción', 'pt' => 'Categoria em exibição'],
            'cfg_sec_playing_type_id_tip'       => ['zh-Hans' => '按点击取片；0 则全站热播（不限分类）', 'zh-Hant' => '按點擊取片；0 則全站熱播（不限分類）', 'en' => 'Ordered by hits; 0 = site-wide hits', 'ja' => '再生数順。0=全站', 'ko' => '조회순; 0=전체', 'de' => 'Nach Hits; 0 = seitenweit', 'fr' => 'Par hits ; 0 = tout le site', 'es' => 'Por hits; 0 = todo el sitio', 'pt' => 'Por hits; 0 = site inteiro'],
            'cfg_sec_playing_title'             => ['zh-Hans' => '首页·正在热播标题', 'zh-Hant' => '首頁·正在熱播標題', 'en' => 'Home playing title', 'ja' => 'ホーム・急上昇見出し', 'ko' => '홈·인기 재생 제목', 'de' => 'Home-Now-Playing-Titel', 'fr' => 'Titre en cours (accueil)', 'es' => 'Título en reproducción', 'pt' => 'Título em exibição'],
            'cfg_sec_playing_title_tip'         => ['zh-Hans' => '空则用主题 i18n', 'zh-Hant' => '空則用主題 i18n', 'en' => 'Empty falls back to theme i18n', 'ja' => '空ならテーマ i18n', 'ko' => '비우면 테마 i18n', 'de' => 'Leer = Theme-i18n', 'fr' => 'Vide = i18n du thème', 'es' => 'Vacío = i18n del tema', 'pt' => 'Vazio = i18n do tema'],
            'cfg_sec_today_type_id'             => ['zh-Hans' => '首页·今日更新分类', 'zh-Hant' => '首頁·今日更新分類', 'en' => 'Home today-updates category', 'ja' => 'ホーム・今日の更新分類', 'ko' => '홈·오늘 업데이트 분류', 'de' => 'Home-Heute-Kategorie', 'fr' => 'Catégorie mises à jour du jour', 'es' => 'Categoría actualizaciones de hoy', 'pt' => 'Categoria atualizações de hoje'],
            'cfg_sec_today_type_id_tip'         => ['zh-Hans' => '按更新时间取片；0 则全站最新', 'zh-Hant' => '按更新時間取片；0 則全站最新', 'en' => 'Ordered by time; 0 = site-wide latest', 'ja' => '更新順。0=全站最新', 'ko' => '시간순; 0=전체 최신', 'de' => 'Nach Zeit; 0 = seitenweit neueste', 'fr' => 'Par date ; 0 = plus récent du site', 'es' => 'Por tiempo; 0 = lo más nuevo del sitio', 'pt' => 'Por tempo; 0 = mais recentes do site'],
            'cfg_sec_today_title'               => ['zh-Hans' => '首页·今日更新标题', 'zh-Hant' => '首頁·今日更新標題', 'en' => 'Home today title', 'ja' => 'ホーム・今日の更新見出し', 'ko' => '홈·오늘 업데이트 제목', 'de' => 'Home-Heute-Titel', 'fr' => 'Titre mises à jour du jour', 'es' => 'Título actualizaciones de hoy', 'pt' => 'Título atualizações de hoje'],
            'cfg_sec_today_title_tip'           => ['zh-Hans' => '空则用主题 i18n', 'zh-Hant' => '空則用主題 i18n', 'en' => 'Empty falls back to theme i18n', 'ja' => '空ならテーマ i18n', 'ko' => '비우면 테마 i18n', 'de' => 'Leer = Theme-i18n', 'fr' => 'Vide = i18n du thème', 'es' => 'Vacío = i18n del tema', 'pt' => 'Vazio = i18n do tema'],
            'cfg_sec_movie_type_id'             => ['zh-Hans' => '首页·高分推荐分类', 'zh-Hant' => '首頁·高分推薦分類', 'en' => 'Home top-rated category', 'ja' => 'ホーム・高評価分類', 'ko' => '홈·고평점 추천 분류', 'de' => 'Home-Top-Bewertung-Kategorie', 'fr' => 'Catégorie mieux notés', 'es' => 'Categoría mejor valorados', 'pt' => 'Categoria melhor avaliados'],
            'cfg_sec_movie_type_id_tip'         => ['zh-Hans' => '按评分取片；留空则用名为「电影片」「电影」的顶级分类', 'zh-Hant' => '按評分取片；留空則用名為「電影片」「電影」的頂級分類', 'en' => 'Ordered by score; empty uses 电影片/电影', 'ja' => '評価順。空なら「电影片／电影」', 'ko' => '평점순; 비우면 「电影片/电影」', 'de' => 'Nach Score; leer = 电影片/电影', 'fr' => 'Par note ; vide = 电影片/电影', 'es' => 'Por puntuación; vacío = 电影片/电影', 'pt' => 'Por nota; vazio = 电影片/电影'],
            'cfg_sec_movie_title'               => ['zh-Hans' => '首页·高分推荐标题', 'zh-Hant' => '首頁·高分推薦標題', 'en' => 'Home top-rated title', 'ja' => 'ホーム・高評価見出し', 'ko' => '홈·고평점 추천 제목', 'de' => 'Home-Top-Bewertung-Titel', 'fr' => 'Titre mieux notés', 'es' => 'Título mejor valorados', 'pt' => 'Título melhor avaliados'],
            'cfg_sec_movie_title_tip'           => ['zh-Hans' => '空则用主题 i18n', 'zh-Hant' => '空則用主題 i18n', 'en' => 'Empty falls back to theme i18n', 'ja' => '空ならテーマ i18n', 'ko' => '비우면 테마 i18n', 'de' => 'Leer = Theme-i18n', 'fr' => 'Vide = i18n du thème', 'es' => 'Vacío = i18n del tema', 'pt' => 'Vazio = i18n do tema'],
            'cfg_sec_short_title'               => ['zh-Hans' => '首页·短视频精选标题', 'zh-Hant' => '首頁·短視頻精選標題', 'en' => 'Home shorts title', 'ja' => 'ホーム・ショート見出し', 'ko' => '홈·숏폼 제목', 'de' => 'Home-Shorts-Titel', 'fr' => 'Titre shorts (accueil)', 'es' => 'Título de shorts', 'pt' => 'Título de shorts'],
            'cfg_sec_short_title_tip'           => ['zh-Hans' => '空则用主题 i18n；分类见上方「短视频/短剧分类」', 'zh-Hant' => '空則用主題 i18n；分類見上方「短視頻/短劇分類」', 'en' => 'Empty falls back to theme i18n; type uses short_drama_type_id', 'ja' => '空ならテーマ i18n。分類は short_drama_type_id', 'ko' => '비우면 테마 i18n; 분류는 short_drama_type_id', 'de' => 'Leer = Theme-i18n; Typ = short_drama_type_id', 'fr' => 'Vide = i18n ; type = short_drama_type_id', 'es' => 'Vacío = i18n; tipo = short_drama_type_id', 'pt' => 'Vazio = i18n; tipo = short_drama_type_id'],
            'cfg_feed_type_ids'                 => ['zh-Hans' => '首页·分类轨道', 'zh-Hant' => '首頁·分類軌道', 'en' => 'Home category rails', 'ja' => 'ホーム・分類レール', 'ko' => '홈·분류 레일', 'de' => 'Home-Kategorieleisten', 'fr' => 'Rails de catégories', 'es' => 'Carriles de categorías', 'pt' => 'Trilhos de categorias'],
            'cfg_feed_type_ids_tip'             => ['zh-Hans' => '首页下方分类横滑段；可动态添加/删除，按配置顺序显示，标题用分类真实名称。留空则整块不显示，不回落写死分类或全部一级分类', 'zh-Hant' => '首頁下方分類橫滑段；可動態新增/刪除，按配置順序顯示，標題用分類真實名稱。留空則整塊不顯示', 'en' => 'Home category rails. Add/remove types in config order; titles use CMS names. Empty hides the block; no hardcoded or all-root fallback', 'ja' => 'ホーム下の分類レール。設定順。空なら非表示', 'ko' => '홈 하단 분류 레일. 설정 순서. 비우면 숨김', 'de' => 'Kategorieleisten unten. Leer = ausgeblendet', 'fr' => 'Rails sous l’accueil. Vide = masqué', 'es' => 'Carriles bajo el inicio. Vacío = oculto', 'pt' => 'Trilhos sob a home. Vazio = oculto'],
            'cfg_catalog_type_ids'              => ['zh-Hans' => '首页·分类标签（分类行）', 'zh-Hant' => '首頁·分類標籤（分類行）', 'en' => 'Home catalog chips: 分类', 'ja' => 'ホーム・カタログ（分類行）', 'ko' => '홈·카탈로그(분류 행)', 'de' => 'Home-Katalog: Kategoriezeile', 'fr' => 'Catalogue accueil : catégories', 'es' => 'Catálogo inicio: categorías', 'pt' => 'Catálogo home: categorias'],
            'cfg_catalog_type_ids_tip'          => ['zh-Hans' => '轮播下「分类」行；可多选，按勾选顺序显示本地分类名。勾选后显示，留空则该行不显示', 'zh-Hant' => '輪播下「分類」行；可多選，按勾選順序顯示。留空則該行不顯示', 'en' => 'Category row under the carousel. Multi-select, local names in config order. Empty hides this row', 'ja' => 'カルーセル下の分類行。空なら非表示', 'ko' => '캐러셀 아래 분류 행. 비우면 숨김', 'de' => 'Kategoriezeile unter Karussell. Leer = aus', 'fr' => 'Ligne catégories sous le carrousel. Vide = masqué', 'es' => 'Fila categorías bajo el carrusel. Vacío = oculta', 'pt' => 'Linha de categorias sob o carrossel. Vazio = oculta'],
            'cfg_catalog_hot_type_ids'          => ['zh-Hans' => '首页·分类标签（热门行）', 'zh-Hant' => '首頁·分類標籤（熱門行）', 'en' => 'Home catalog chips: 热门', 'ja' => 'ホーム・カタログ（人気行）', 'ko' => '홈·카탈로그(인기 행)', 'de' => 'Home-Katalog: Hot-Zeile', 'fr' => 'Catalogue accueil : populaires', 'es' => 'Catálogo inicio: populares', 'pt' => 'Catálogo home: populares'],
            'cfg_catalog_hot_type_ids_tip'      => ['zh-Hans' => '轮播下「热门」行；可多选，按勾选顺序显示本地分类名。勾选后显示，留空则该行不显示', 'zh-Hant' => '輪播下「熱門」行；可多選。留空則該行不顯示', 'en' => 'Hot row under the carousel. Multi-select, local names in config order. Empty hides this row', 'ja' => 'カルーセル下の人気行。空なら非表示', 'ko' => '캐러셀 아래 인기 행. 비우면 숨김', 'de' => 'Hot-Zeile unter Karussell. Leer = aus', 'fr' => 'Ligne populaires sous le carrousel. Vide = masqué', 'es' => 'Fila populares bajo el carrusel. Vacío = oculta', 'pt' => 'Linha populares sob o carrossel. Vazio = oculta'],
            'cfg_catalog_featured_type_ids'     => ['zh-Hans' => '首页·分类标签（精选行）', 'zh-Hant' => '首頁·分類標籤（精選行）', 'en' => 'Home catalog chips: 精选', 'ja' => 'ホーム・カタログ（注目行）', 'ko' => '홈·카탈로그(추천 행)', 'de' => 'Home-Katalog: Featured-Zeile', 'fr' => 'Catalogue accueil : sélection', 'es' => 'Catálogo inicio: destacados', 'pt' => 'Catálogo home: destaques'],
            'cfg_catalog_featured_type_ids_tip' => ['zh-Hans' => '轮播下「精选」行；可多选，按勾选顺序显示本地分类名。勾选后显示，留空则该行不显示', 'zh-Hant' => '輪播下「精選」行；可多選。留空則該行不顯示', 'en' => 'Featured row under the carousel. Multi-select, local names in config order. Empty hides this row', 'ja' => 'カルーセル下の注目行。空なら非表示', 'ko' => '캐러셀 아래 추천 행. 비우면 숨김', 'de' => 'Featured-Zeile unter Karussell. Leer = aus', 'fr' => 'Ligne sélection sous le carrousel. Vide = masqué', 'es' => 'Fila destacados bajo el carrusel. Vacío = oculta', 'pt' => 'Linha destaques sob o carrossel. Vazio = oculta'],
            'cfg_ad_home_grid_h'                => ['zh-Hans' => '首页·宫格广告', 'zh-Hant' => '首頁·宮格廣告', 'en' => 'Home icon grid ads', 'ja' => 'ホーム・アイコングリッド広告', 'ko' => '홈·아이콘 그리드 광고', 'de' => 'Home-Icon-Raster-Anzeigen', 'fr' => 'Pubs grille icônes (accueil)', 'es' => 'Anuncios de cuadrícula (inicio)', 'pt' => 'Anúncios em grade (home)'],
            'cfg_ad_home_grid_h_tip'            => ['zh-Hans' => '顶部横滑方卡；可上传多条图+链接。留空则不显示，不回落全站广告位、不演示', 'zh-Hant' => '頂部橫滑方卡；可上傳多條圖+連結。留空則不顯示', 'en' => 'Top horizontal icon cards. Empty hides the slot; no site-ad or demo fallback', 'ja' => '上部の横スクロール枠。空なら非表示', 'ko' => '상단 가로 카드. 비우면 숨김', 'de' => 'Obere Icon-Karten. Leer = aus', 'fr' => 'Cartes icônes en haut. Vide = masqué', 'es' => 'Tarjetas superiores. Vacío = oculto', 'pt' => 'Cartões no topo. Vazio = oculto'],
            'cfg_ad_home_carousel'              => ['zh-Hans' => '首页·轮播广告', 'zh-Hant' => '首頁·輪播廣告', 'en' => 'Home carousel ads', 'ja' => 'ホーム・カルーセル広告', 'ko' => '홈·캐러셀 광고', 'de' => 'Home-Karussell-Anzeigen', 'fr' => 'Pubs carrousel (accueil)', 'es' => 'Anuncios carrusel (inicio)', 'pt' => 'Anúncios carrossel (home)'],
            'cfg_ad_home_carousel_tip'          => ['zh-Hans' => '目录区轮播横幅；可上传多条。留空则不显示，不回落全站广告位、不演示', 'zh-Hant' => '目錄區輪播橫幅；可上傳多條。留空則不顯示', 'en' => 'Catalog carousel. Empty hides the slot; no site-ad or demo fallback', 'ja' => 'カタログカルーセル。空なら非表示', 'ko' => '카탈로그 캐러셀. 비우면 숨김', 'de' => 'Katalog-Karussell. Leer = aus', 'fr' => 'Carrousel catalogue. Vide = masqué', 'es' => 'Carrusel de catálogo. Vacío = oculto', 'pt' => 'Carrossel do catálogo. Vazio = oculto'],
            'cfg_ad_home_vip_grid'              => ['zh-Hans' => '首页·VIP下宫格广告', 'zh-Hant' => '首頁·VIP下宮格廣告', 'en' => 'Home VIP grid ads', 'ja' => 'ホーム・VIP下グリッド広告', 'ko' => '홈·VIP 하단 그리드 광고', 'de' => 'Home-VIP-Raster-Anzeigen', 'fr' => 'Pubs grille VIP', 'es' => 'Anuncios cuadrícula VIP', 'pt' => 'Anúncios grade VIP'],
            'cfg_ad_home_vip_grid_tip'          => ['zh-Hans' => '短视频精选下方宫格，与顶部宫格分开配置。留空则不显示，不回落全站广告位、不演示', 'zh-Hant' => '短視頻精選下方宮格，與頂部宮格分開配置。留空則不顯示', 'en' => 'Grid below shorts; independent from the top grid. Empty hides the slot; no site-ad or demo fallback', 'ja' => 'ショート下のグリッド。空なら非表示', 'ko' => '숏폼 아래 그리드. 비우면 숨김', 'de' => 'Raster unter Shorts. Leer = aus', 'fr' => 'Grille sous shorts. Vide = masqué', 'es' => 'Cuadrícula bajo shorts. Vacío = oculto', 'pt' => 'Grade sob shorts. Vazio = oculto'],
            'cfg_ad_home_cat_banner'            => ['zh-Hans' => '首页·分类横幅广告', 'zh-Hant' => '首頁·分類橫幅廣告', 'en' => 'Home category banner ads', 'ja' => 'ホーム・分類バナー広告', 'ko' => '홈·분류 배너 광고', 'de' => 'Home-Kategoriebanner', 'fr' => 'Bannières catégories', 'es' => 'Banners de categoría', 'pt' => 'Banners de categoria'],
            'cfg_ad_home_cat_banner_tip'        => ['zh-Hans' => '分类流段间与尾部横幅，按已配条目各出一条（不重复铺满）。留空则不显示，不回落全站广告位、不演示', 'zh-Hant' => '分類流段間與尾部橫幅，按已配條目各出一條。留空則不顯示', 'en' => 'Category-stream banners: one per configured row (no cloning to fill). Empty hides the slot; no site-ad or demo fallback', 'ja' => '分類ストリームのバナー。空なら非表示', 'ko' => '분류 스트림 배너. 비우면 숨김', 'de' => 'Banner im Kategorie-Stream. Leer = aus', 'fr' => 'Bannières du flux catégories. Vide = masqué', 'es' => 'Banners del flujo de categorías. Vacío = oculto', 'pt' => 'Banners do fluxo de categorias. Vazio = oculto'],
            'cfg_ad_home_floating'              => ['zh-Hans' => '首页·左右漂浮广告', 'zh-Hant' => '首頁·左右漂浮廣告', 'en' => 'Home floating ads', 'ja' => 'ホーム・左右フローティング広告', 'ko' => '홈·좌우 플로팅 광고', 'de' => 'Home-Floating-Anzeigen', 'fr' => 'Pubs flottantes', 'es' => 'Anuncios flotantes', 'pt' => 'Anúncios flutuantes'],
            'cfg_ad_home_floating_tip'          => ['zh-Hans' => '最多两条：第一条左侧、第二条右侧。留空则不显示，不回落 ads.double、不演示', 'zh-Hant' => '最多兩條：第一條左側、第二條右側。留空則不顯示', 'en' => 'Up to two rows: first=left, second=right. Empty hides the slot; no ads.double or demo fallback', 'ja' => '最大2件（左・右）。空なら非表示', 'ko' => '최대 2개(좌/우). 비우면 숨김', 'de' => 'Max. 2 (links/rechts). Leer = aus', 'fr' => '2 max (gauche/droite). Vide = masqué', 'es' => 'Máx. 2 (izq/der). Vacío = oculto', 'pt' => 'Máx. 2 (esq/dir). Vazio = oculto'],
            'cfg_ad_type_carousel'              => ['zh-Hans' => '分类页·顶通/幻灯广告', 'zh-Hant' => '分類頁·頂通/幻燈廣告', 'en' => 'Type page carousel ads', 'ja' => '分類ページ・上部カルーセル', 'ko' => '분류 페이지·상단 캐러셀', 'de' => 'Typseiten-Karussell', 'fr' => 'Carrousel page type', 'es' => 'Carrusel página de tipo', 'pt' => 'Carrossel da página de tipo'],
            'cfg_ad_type_carousel_tip'          => ['zh-Hans' => '视频分类页顶部横幅幻灯；可上传多条图+链接。留空则不显示，不回落全站广告位、不演示', 'zh-Hant' => '視頻分類頁頂部橫幅幻燈；可上傳多條。留空則不顯示', 'en' => 'Category-page top carousel. Empty hides the slot; no site-ad or demo fallback', 'ja' => '分類ページ上部カルーセル。空なら非表示', 'ko' => '분류 페이지 상단 캐러셀. 비우면 숨김', 'de' => 'Oberes Karussell. Leer = aus', 'fr' => 'Carrousel haut. Vide = masqué', 'es' => 'Carrusel superior. Vacío = oculto', 'pt' => 'Carrossel superior. Vazio = oculto'],
            'cfg_ad_type_insert'                => ['zh-Hans' => '分类页·网格插页广告', 'zh-Hant' => '分類頁·網格插頁廣告', 'en' => 'Type page in-grid ads', 'ja' => '分類ページ・グリッド挿入広告', 'ko' => '분류 페이지·그리드 삽입 광고', 'de' => 'Typseiten-Rasteranzeigen', 'fr' => 'Pubs dans la grille', 'es' => 'Anuncios en la cuadrícula', 'pt' => 'Anúncios na grade'],
            'cfg_ad_type_insert_tip'            => ['zh-Hans' => '视频分类页网格每 4 条后插 1 张，按已配条目各出一条（不重复铺满）。留空则不显示，不回落全站广告位、不演示', 'zh-Hant' => '視頻分類頁網格每 4 條後插 1 張。留空則不顯示', 'en' => 'In-grid ads after every 4 videos: one per configured row (no cloning to fill). Empty hides the slot; no site-ad or demo fallback', 'ja' => '4本ごとに1枚挿入。空なら非表示', 'ko' => '영상 4개마다 1개 삽입. 비우면 숨김', 'de' => 'Nach je 4 Videos eine Anzeige. Leer = aus', 'fr' => '1 pub tous les 4 titres. Vide = masqué', 'es' => '1 anuncio cada 4. Vacío = oculto', 'pt' => '1 anúncio a cada 4. Vazio = oculto'],
            'cfg_ad_series_icons'               => ['zh-Hans' => '剧集详情·播放器下图标广告', 'zh-Hant' => '劇集詳情·播放器下圖標廣告', 'en' => 'Series detail: icons under player', 'ja' => 'シリーズ詳細・プレーヤー下アイコン', 'ko' => '시리즈 상세·플레이어 아래 아이콘', 'de' => 'Serien-Detail: Icons unter Player', 'fr' => 'Séries : icônes sous lecteur', 'es' => 'Series: iconos bajo el reproductor', 'pt' => 'Séries: ícones sob o player'],
            'cfg_ad_series_icons_tip'           => ['zh-Hans' => '剧集详情播放器下方横滑方卡；每条需配图和跳转链接，缺任一则该条不渲染。留空则整块不显示，不回落全站广告位、不演示、不写死图标', 'zh-Hant' => '劇集詳情播放器下方橫滑方卡；每條需配圖和連結。留空則整塊不顯示', 'en' => 'Horizontal icon row under the series player. Each row needs both image and link; incomplete rows are skipped. Empty hides the slot; no site-ad, demo, or hard-coded icons', 'ja' => 'プレーヤー下のアイコン行。画像とリンク必須。空なら非表示', 'ko' => '플레이어 아래 아이콘. 이미지+링크 필수. 비우면 숨김', 'de' => 'Icon-Zeile unter Player. Bild+Link nötig. Leer = aus', 'fr' => 'Icônes sous le lecteur. Image+lien requis. Vide = masqué', 'es' => 'Iconos bajo el reproductor. Imagen+enlace. Vacío = oculto', 'pt' => 'Ícones sob o player. Imagem+link. Vazio = oculto'],
            'cfg_ad_series_list'                => ['zh-Hans' => '剧集列表·页内广告', 'zh-Hant' => '劇集列表·頁內廣告', 'en' => 'Series list page ads', 'ja' => 'シリーズ一覧・ページ内広告', 'ko' => '시리즈 목록·페이지 광고', 'de' => 'Serienlisten-Anzeigen', 'fr' => 'Pubs page liste séries', 'es' => 'Anuncios lista de series', 'pt' => 'Anúncios da lista de séries'],
            'cfg_ad_series_list_tip'            => ['zh-Hans' => '剧集列表页内横滑广告；每条需配图和跳转链接。留空则整块不显示，不回落全站广告位、不演示', 'zh-Hant' => '劇集列表頁內橫滑廣告；每條需配圖和連結。留空則整塊不顯示', 'en' => 'Series list in-page ads. Each row needs both image and link. Empty hides the slot; no site-ad or demo fallback', 'ja' => '一覧内横スクロール広告。空なら非表示', 'ko' => '목록 내 가로 광고. 비우면 숨김', 'de' => 'In-page-Anzeigen. Leer = aus', 'fr' => 'Pubs in-page. Vide = masqué', 'es' => 'Anuncios in-page. Vacío = oculto', 'pt' => 'Anúncios in-page. Vazio = oculto'],
            'cfg_ai_cases'                      => ['zh-Hans' => 'AI·案例展示', 'zh-Hant' => 'AI·案例展示', 'en' => 'AI showcase cases', 'ja' => 'AI・事例展示', 'ko' => 'AI·사례 전시', 'de' => 'AI-Fallbeispiele', 'fr' => 'Cas AI', 'es' => 'Casos de IA', 'pt' => 'Casos de IA'],
            'cfg_ai_cases_tip'                  => ['zh-Hans' => '每条填「图片 + 标题 + 提示词」；标题可空（空则用提示词前缀）。同款创作默认 /ai/create/43。缺图或缺提示词则该条不展示', 'zh-Hant' => '每條填「圖片 + 標題 + 提示詞」；標題可空。同款創作預設 /ai/create/43。缺圖或缺提示詞則不展示', 'en' => 'Each row: image + title + prompt; title optional (falls back to prompt prefix). Create link defaults to /ai/create/43. Missing image or prompt skips the row', 'ja' => '各行：画像＋タイトル＋プロンプト。タイトル任意。作成は /ai/create/43。欠けると非表示', 'ko' => '각 행: 이미지+제목+프롬프트. 제목 선택. 생성 /ai/create/43. 누락 시 숨김', 'de' => 'Zeile: Bild+Titel+Prompt. Titel optional. Create=/ai/create/43. Unvollständig = aus', 'fr' => 'Ligne : image+titre+prompt. Titre optionnel. Création=/ai/create/43', 'es' => 'Fila: imagen+título+prompt. Título opcional. Crear=/ai/create/43', 'pt' => 'Linha: imagem+título+prompt. Título opcional. Criar=/ai/create/43'],

            // 专页 UI（控制器）
            'ui_recommended_title' => ['zh-Hans' => '高分推荐', 'zh-Hant' => '高分推薦', 'en' => 'Top rated', 'ja' => '高評価', 'ko' => '고평점 추천', 'de' => 'Top bewertet', 'fr' => 'Mieux notés', 'es' => 'Mejor valorados', 'pt' => 'Melhor avaliados'],
            'ui_series_ended'      => ['zh-Hans' => '已完结', 'zh-Hant' => '已完結', 'en' => 'Completed', 'ja' => '完結', 'ko' => '완결', 'de' => 'Abgeschlossen', 'fr' => 'Terminé', 'es' => 'Finalizado', 'pt' => 'Concluído'],
            'ui_series_updating'   => ['zh-Hans' => '更新中', 'zh-Hant' => '更新中', 'en' => 'Updating', 'ja' => '更新中', 'ko' => '업데이트 중', 'de' => 'Wird aktualisiert', 'fr' => 'En cours', 'es' => 'Actualizando', 'pt' => 'Atualizando'],
            'ui_series_ongoing'    => ['zh-Hans' => '连载中', 'zh-Hant' => '連載中', 'en' => 'Ongoing', 'ja' => '連載中', 'ko' => '연재 중', 'de' => 'Laufend', 'fr' => 'En cours', 'es' => 'En emisión', 'pt' => 'Em andamento'],
            'ui_episode_n'         => ['zh-Hans' => '第 {n} 集', 'zh-Hant' => '第 {n} 集', 'en' => 'Episode {n}', 'ja' => '第{n}話', 'ko' => '{n}화', 'de' => 'Folge {n}', 'fr' => 'Épisode {n}', 'es' => 'Episodio {n}', 'pt' => 'Episódio {n}'],
            'ui_updated_mn'        => ['zh-Hans' => '已更新 {m} / {n} 集', 'zh-Hant' => '已更新 {m} / {n} 集', 'en' => 'Updated {m} / {n}', 'ja' => '{m} / {n} 話まで更新', 'ko' => '{m} / {n}화 업데이트', 'de' => 'Aktualisiert {m} / {n}', 'fr' => 'Mis à jour {m} / {n}', 'es' => 'Actualizado {m} / {n}', 'pt' => 'Atualizado {m} / {n}'],
            'ui_ai_image_name'     => ['zh-Hans' => 'AI 生图', 'zh-Hant' => 'AI 生圖', 'en' => 'AI image', 'ja' => 'AI画像生成', 'ko' => 'AI 이미지', 'de' => 'KI-Bild', 'fr' => 'Image IA', 'es' => 'Imagen IA', 'pt' => 'Imagem IA'],
            'ui_ai_image_desc'     => ['zh-Hans' => '填写提示词，创作图片。', 'zh-Hant' => '填寫提示詞，創作圖片。', 'en' => 'Enter a prompt to create an image.', 'ja' => 'プロンプトを入力して画像を作成します。', 'ko' => '프롬프트를 입력해 이미지를 만드세요.', 'de' => 'Prompt eingeben und Bild erzeugen.', 'fr' => 'Saisissez un prompt pour créer une image.', 'es' => 'Escribe un prompt para crear una imagen.', 'pt' => 'Digite um prompt para criar uma imagem.'],
            'ui_unknown_tool'      => ['zh-Hans' => '未知工具', 'zh-Hant' => '未知工具', 'en' => 'Unknown tool', 'ja' => '不明なツール', 'ko' => '알 수 없는 도구', 'de' => 'Unbekanntes Tool', 'fr' => 'Outil inconnu', 'es' => 'Herramienta desconocida', 'pt' => 'Ferramenta desconhecida'],
        ];

        return $map;
    }
}
