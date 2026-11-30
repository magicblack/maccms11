 
/** 自动生成：node scripts/sync-pb-kit-catalog.mjs — 勿手改 */
import type { PbKitItem } from '@/views/theme_design/types'

export type MockSeedBlock = {
  id: string
  component: string
  label: string
  enabled: boolean
  props?: Record<string, unknown>
}

export const PB_KIT_CATALOG: PbKitItem[] = [
  {
    "id": "carousel-compact",
    "name": "carousel-compact",
    "category": "carousel",
    "kind": "carousel",
    "palette": true,
    "props_schema": {
      "bind": {
        "label": "bind",
        "default": "vod",
        "type": "select",
        "options": [
          {
            "label": "vod",
            "value": "vod"
          },
          {
            "label": "manga",
            "value": "manga"
          },
          {
            "label": "art",
            "value": "art"
          }
        ]
      },
      "type": {
        "label": "分类 ID",
        "default": 0,
        "type": "number"
      },
      "num": {
        "label": "count",
        "default": 5,
        "type": "number"
      },
      "by": {
        "label": "sort",
        "default": "hits_day",
        "type": "select",
        "options": [
          {
            "label": "time",
            "value": "time"
          },
          {
            "label": "hits",
            "value": "hits"
          },
          {
            "label": "hits_day",
            "value": "hits_day"
          },
          {
            "label": "hits_week",
            "value": "hits_week"
          },
          {
            "label": "hits_month",
            "value": "hits_month"
          },
          {
            "label": "score",
            "value": "score"
          }
        ]
      }
    }
  },
  {
    "id": "carousel-fullbleed",
    "name": "carousel-fullbleed",
    "category": "carousel",
    "kind": "carousel",
    "palette": true,
    "props_schema": {
      "bind": {
        "label": "bind",
        "default": "vod",
        "type": "select",
        "options": [
          {
            "label": "vod",
            "value": "vod"
          },
          {
            "label": "manga",
            "value": "manga"
          },
          {
            "label": "art",
            "value": "art"
          }
        ]
      },
      "type": {
        "label": "分类 ID",
        "default": 0,
        "type": "number"
      },
      "num": {
        "label": "count",
        "default": 6,
        "type": "number"
      },
      "by": {
        "label": "sort",
        "default": "hits",
        "type": "select",
        "options": [
          {
            "label": "time",
            "value": "time"
          },
          {
            "label": "hits",
            "value": "hits"
          },
          {
            "label": "hits_day",
            "value": "hits_day"
          },
          {
            "label": "hits_week",
            "value": "hits_week"
          },
          {
            "label": "hits_month",
            "value": "hits_month"
          },
          {
            "label": "score",
            "value": "score"
          }
        ]
      }
    }
  },
  {
    "id": "manga_home_spotlight",
    "name": "轮播 · 主推位",
    "category": "carousel",
    "kind": "carousel",
    "palette": false,
    "props_schema": {
      "bind": {
        "label": "bind",
        "default": "manga",
        "type": "select",
        "options": [
          {
            "label": "vod",
            "value": "vod"
          },
          {
            "label": "manga",
            "value": "manga"
          },
          {
            "label": "art",
            "value": "art"
          }
        ]
      },
      "type": {
        "label": "分类 ID",
        "default": 0,
        "type": "number"
      },
      "num": {
        "label": "count",
        "default": 7,
        "type": "number"
      },
      "by": {
        "label": "sort",
        "default": "hits_month",
        "type": "select",
        "options": [
          {
            "label": "time",
            "value": "time"
          },
          {
            "label": "hits",
            "value": "hits"
          },
          {
            "label": "hits_day",
            "value": "hits_day"
          },
          {
            "label": "hits_week",
            "value": "hits_week"
          },
          {
            "label": "hits_month",
            "value": "hits_month"
          },
          {
            "label": "score",
            "value": "score"
          }
        ]
      },
      "title": {
        "label": "title",
        "default": "为你推荐",
        "type": "text"
      },
      "subtitle": {
        "label": "subtitle",
        "default": "Pick你的最爱！",
        "type": "text"
      },
      "show_hero": {
        "label": "show_hero",
        "default": true,
        "type": "switch"
      }
    }
  },
  {
    "id": "manga_mosaic_hero",
    "name": "轮播 · 拼贴宫格",
    "category": "carousel",
    "kind": "carousel",
    "palette": false,
    "props_schema": {
      "bind": {
        "label": "bind",
        "default": "manga",
        "type": "select",
        "options": [
          {
            "label": "vod",
            "value": "vod"
          },
          {
            "label": "manga",
            "value": "manga"
          },
          {
            "label": "art",
            "value": "art"
          }
        ]
      },
      "type": {
        "label": "分类 ID",
        "default": 0,
        "type": "number"
      },
      "num": {
        "label": "count",
        "default": 24,
        "type": "number"
      },
      "by": {
        "label": "sort",
        "default": "hits_week",
        "type": "select",
        "options": [
          {
            "label": "time",
            "value": "time"
          },
          {
            "label": "hits",
            "value": "hits"
          },
          {
            "label": "hits_day",
            "value": "hits_day"
          },
          {
            "label": "hits_week",
            "value": "hits_week"
          },
          {
            "label": "hits_month",
            "value": "hits_month"
          },
          {
            "label": "score",
            "value": "score"
          }
        ]
      }
    }
  },
  {
    "id": "novel_home_banner",
    "name": "轮播 · 图文焦点",
    "category": "carousel",
    "kind": "carousel",
    "palette": false,
    "props_schema": {
      "bind": {
        "label": "bind",
        "default": "art",
        "type": "select",
        "options": [
          {
            "label": "vod",
            "value": "vod"
          },
          {
            "label": "manga",
            "value": "manga"
          },
          {
            "label": "art",
            "value": "art"
          }
        ]
      },
      "type": {
        "label": "分类 ID",
        "default": 0,
        "type": "number"
      },
      "num": {
        "label": "count",
        "default": 6,
        "type": "number"
      },
      "by": {
        "label": "sort",
        "default": "hits_week",
        "type": "select",
        "options": [
          {
            "label": "time",
            "value": "time"
          },
          {
            "label": "hits",
            "value": "hits"
          },
          {
            "label": "hits_day",
            "value": "hits_day"
          },
          {
            "label": "hits_week",
            "value": "hits_week"
          },
          {
            "label": "hits_month",
            "value": "hits_month"
          },
          {
            "label": "score",
            "value": "score"
          }
        ]
      }
    }
  },
  {
    "id": "vod_carousel",
    "name": "轮播 · 标准大图",
    "category": "carousel",
    "kind": "carousel",
    "palette": true,
    "props_schema": {
      "bind": {
        "label": "bind",
        "default": "vod",
        "type": "select",
        "options": [
          {
            "label": "vod",
            "value": "vod"
          },
          {
            "label": "manga",
            "value": "manga"
          },
          {
            "label": "art",
            "value": "art"
          }
        ]
      },
      "type": {
        "label": "分类 ID",
        "default": 0,
        "type": "number"
      },
      "num": {
        "label": "count",
        "default": 6,
        "type": "number"
      },
      "by": {
        "label": "sort",
        "default": "hits_month",
        "type": "select",
        "options": [
          {
            "label": "time",
            "value": "time"
          },
          {
            "label": "hits",
            "value": "hits"
          },
          {
            "label": "hits_day",
            "value": "hits_day"
          },
          {
            "label": "hits_week",
            "value": "hits_week"
          },
          {
            "label": "hits_month",
            "value": "hits_month"
          },
          {
            "label": "score",
            "value": "score"
          }
        ]
      },
      "level": {
        "label": "level",
        "default": "9",
        "type": "text"
      },
      "fill_by": {
        "label": "sort",
        "default": "hits_month",
        "type": "select",
        "options": [
          {
            "label": "hits",
            "value": "hits"
          },
          {
            "label": "hits_day",
            "value": "hits_day"
          },
          {
            "label": "hits_week",
            "value": "hits_week"
          },
          {
            "label": "hits_month",
            "value": "hits_month"
          },
          {
            "label": "score",
            "value": "score"
          },
          {
            "label": "time",
            "value": "time"
          }
        ]
      }
    }
  },
  {
    "id": "ads_grid",
    "name": "广告宫格",
    "category": "chrome",
    "kind": "content",
    "palette": true,
    "props_schema": {
      "variant": {
        "label": "select",
        "default": "default",
        "type": "text"
      },
      "items": {
        "label": "ads_grid_items",
        "default": [
          {
            "id": "ad_vip",
            "label": "会员福利",
            "href": "",
            "cover": "/upload/images/20260824-1/ec798fdebb7e11fce71abd4a0f85135a.jpg"
          },
          {
            "id": "ad_hot",
            "label": "热播推荐",
            "href": "",
            "cover": "/upload/images/20260816-1/f92f968e8462ea96e0ac7a3bd7b7eb5f.jpg"
          },
          {
            "id": "ad_new",
            "label": "新片速递",
            "href": "",
            "cover": "/upload/images/20260816-1/fb53083c113cf64522a09a9067034f19.jpg"
          },
          {
            "id": "ad_rank",
            "label": "排行榜",
            "href": "",
            "cover": "/upload/images/20260816-1/c19344077e9658606e6b7d0933922f11.jpg"
          },
          {
            "id": "ad_coin",
            "label": "充值有礼",
            "href": "",
            "cover": "/upload/images/20260824-1/43a021b33a25035b30c170d55db63b27.jpg"
          },
          {
            "id": "ad_topic",
            "label": "精选专题",
            "href": "",
            "cover": "/upload/images/20260825-1/4bc50c7e1671ba0b486b062ff414b560.jpg"
          },
          {
            "id": "ad_manga",
            "label": "漫画专区",
            "href": "",
            "cover": "/upload/art/20260303-1/a0c736c4564c367ce1604777b1ea0d1b.png"
          },
          {
            "id": "ad_novel",
            "label": "小说专区",
            "href": "",
            "cover": "/upload/art/20260303-1/eacbc602204dc0900686df5f7a8e11eb.png"
          },
          {
            "id": "ad_live",
            "label": "限时活动",
            "href": "",
            "cover": "/upload/images/20260824-1/469fc9a6f1e960af7c38ebea4d00d881.png"
          },
          {
            "id": "ad_more",
            "label": "更多精彩",
            "href": "",
            "cover": "/upload/images/20260822-1/17b61e4b1625f3f88079586e9b04560b.png"
          }
        ],
        "type": "text"
      }
    }
  },
  {
    "id": "channel_strip",
    "name": "频道条",
    "category": "chrome",
    "kind": "chrome",
    "palette": true,
    "props_schema": {
      "compact": {
        "label": "channel_compact",
        "default": false,
        "type": "switch"
      },
      "chip_limit": {
        "label": "channel_chips",
        "default": 11,
        "type": "number"
      },
      "show_icons": {
        "label": "channel_icons",
        "default": true,
        "type": "switch"
      },
      "show_more": {
        "label": "channel_more",
        "default": true,
        "type": "switch"
      },
      "show_live": {
        "label": "channel_live",
        "default": false,
        "type": "switch"
      },
      "show_gbook": {
        "label": "channel_gbook",
        "default": true,
        "type": "switch"
      },
      "show_map": {
        "label": "channel_map",
        "default": true,
        "type": "switch"
      }
    }
  },
  {
    "id": "friend_links",
    "name": "友情链接",
    "category": "chrome",
    "kind": "chrome",
    "palette": true,
    "props_schema": {
      "num": {
        "label": "count",
        "default": 50,
        "type": "number"
      }
    }
  },
  {
    "id": "columns",
    "name": "双栏布局",
    "category": "layout",
    "kind": "columns",
    "palette": true,
    "props_schema": {
      "col_left": {
        "label": "col_left",
        "default": 8,
        "type": "number"
      },
      "col_right": {
        "label": "col_right",
        "default": 4,
        "type": "number"
      },
      "stack_at": {
        "label": "stack_at",
        "default": 720,
        "type": "number"
      }
    }
  },
  {
    "id": "filmstrip_layout",
    "name": "环绕布局",
    "category": "layout",
    "kind": "filmstrip",
    "palette": true,
    "props_schema": {}
  },
  {
    "id": "grid",
    "name": "自适应网格",
    "category": "layout",
    "kind": "grid",
    "palette": true,
    "props_schema": {
      "variant": {
        "label": "grid_variant",
        "default": "auto",
        "type": "select",
        "options": [
          {
            "label": "auto",
            "value": "auto"
          },
          {
            "label": "rankmods",
            "value": "rankmods"
          }
        ]
      },
      "min": {
        "label": "grid_min",
        "default": "280px",
        "type": "text"
      }
    }
  },
  {
    "id": "section",
    "name": "分区容器",
    "category": "layout",
    "kind": "section",
    "palette": false,
    "props_schema": {
      "title": {
        "label": "title",
        "default": "",
        "type": "text"
      },
      "title_mode": {
        "label": "title_mode",
        "default": "custom",
        "type": "select",
        "options": [
          {
            "label": "custom",
            "value": "custom"
          },
          {
            "label": "type_name",
            "value": "type_name"
          }
        ]
      },
      "title_key": {
        "label": "title_key",
        "default": "",
        "type": "text"
      },
      "icon": {
        "label": "icon",
        "default": "",
        "type": "select",
        "options": [
          {
            "label": "",
            "value": ""
          },
          {
            "label": "fire",
            "value": "fire"
          },
          {
            "label": "book",
            "value": "book"
          },
          {
            "label": "collection",
            "value": "collection"
          },
          {
            "label": "bar-chart",
            "value": "bar-chart"
          },
          {
            "label": "newspaper",
            "value": "newspaper"
          },
          {
            "label": "broadcast",
            "value": "broadcast"
          }
        ]
      },
      "variant": {
        "label": "variant",
        "default": "plain",
        "type": "select",
        "options": [
          {
            "label": "plain",
            "value": "plain"
          },
          {
            "label": "card",
            "value": "card"
          }
        ]
      },
      "more_url": {
        "label": "more_url",
        "default": "",
        "type": "text"
      },
      "show_more": {
        "label": "show_more",
        "default": true,
        "type": "switch"
      },
      "head_sort": {
        "label": "section_head_sort",
        "default": "",
        "type": "select",
        "options": [
          {
            "label": "",
            "value": ""
          },
          {
            "label": "vod_show",
            "value": "vod_show"
          },
          {
            "label": "vod_index",
            "value": "vod_index"
          },
          {
            "label": "content_show",
            "value": "content_show"
          }
        ]
      },
      "sort_route": {
        "label": "section_sort_route",
        "default": "show",
        "type": "select",
        "options": [
          {
            "label": "index",
            "value": "index"
          },
          {
            "label": "type",
            "value": "type"
          },
          {
            "label": "show",
            "value": "show"
          }
        ]
      }
    }
  },
  {
    "id": "spacer",
    "name": "间距",
    "category": "layout",
    "kind": "spacer",
    "palette": true,
    "props_schema": {
      "size": {
        "label": "spacer_size",
        "default": "md",
        "type": "select",
        "options": [
          {
            "label": "sm",
            "value": "sm"
          },
          {
            "label": "md",
            "value": "md"
          },
          {
            "label": "lg",
            "value": "lg"
          }
        ]
      }
    }
  },
  {
    "id": "actor_list",
    "name": "演员列表",
    "category": "list",
    "kind": "content",
    "palette": false,
    "props_schema": {
      "type": {
        "label": "分类 ID",
        "default": 0,
        "type": "number"
      },
      "num": {
        "label": "count",
        "default": 12,
        "type": "number"
      },
      "by": {
        "label": "sort",
        "default": "time",
        "type": "select",
        "options": [
          {
            "label": "time",
            "value": "time"
          },
          {
            "label": "hits",
            "value": "hits"
          },
          {
            "label": "hits_day",
            "value": "hits_day"
          },
          {
            "label": "hits_week",
            "value": "hits_week"
          },
          {
            "label": "hits_month",
            "value": "hits_month"
          },
          {
            "label": "score",
            "value": "score"
          }
        ]
      },
      "order": {
        "label": "order",
        "default": "desc",
        "type": "select",
        "options": [
          {
            "label": "desc",
            "value": "desc"
          },
          {
            "label": "asc",
            "value": "asc"
          }
        ]
      },
      "paging": {
        "label": "paging",
        "default": false,
        "type": "switch"
      },
      "pageurl": {
        "label": "pageurl",
        "default": "actor/show",
        "type": "text"
      },
      "card": {
        "label": "card",
        "default": "poster-h",
        "type": "select",
        "options": [
          {
            "label": "poster-h",
            "value": "poster-h"
          },
          {
            "label": "poster-v",
            "value": "poster-v"
          }
        ]
      },
      "ratio": {
        "label": "cover_ratio",
        "default": "default",
        "type": "text"
      }
    }
  },
  {
    "id": "art_list",
    "name": "资讯列表",
    "category": "list",
    "kind": "content",
    "palette": false,
    "props_schema": {
      "num": {
        "label": "count",
        "default": 8,
        "type": "number"
      },
      "type": {
        "label": "分类 ID",
        "default": 0,
        "type": "number"
      },
      "by": {
        "label": "sort",
        "default": "time",
        "type": "select",
        "options": [
          {
            "label": "time",
            "value": "time"
          },
          {
            "label": "hits",
            "value": "hits"
          },
          {
            "label": "hits_day",
            "value": "hits_day"
          },
          {
            "label": "hits_week",
            "value": "hits_week"
          },
          {
            "label": "hits_month",
            "value": "hits_month"
          },
          {
            "label": "score",
            "value": "score"
          }
        ]
      },
      "order": {
        "label": "order",
        "default": "desc",
        "type": "select",
        "options": [
          {
            "label": "desc",
            "value": "desc"
          },
          {
            "label": "asc",
            "value": "asc"
          }
        ]
      },
      "render": {
        "label": "layout",
        "default": "grid",
        "type": "select",
        "options": [
          {
            "label": "grid",
            "value": "grid"
          },
          {
            "label": "list",
            "value": "list"
          },
          {
            "label": "slider",
            "value": "slider"
          }
        ]
      },
      "text_only": {
        "label": "text_only",
        "default": false,
        "type": "switch"
      },
      "list_variant": {
        "label": "list_variant",
        "default": "",
        "type": "select",
        "options": [
          {
            "label": "",
            "value": ""
          },
          {
            "label": "novel-home",
            "value": "novel-home"
          }
        ]
      },
      "paging": {
        "label": "paging",
        "default": false,
        "type": "switch"
      },
      "pageurl": {
        "label": "pageurl",
        "default": "art/show",
        "type": "text"
      },
      "card": {
        "label": "card",
        "default": "poster-h",
        "type": "select",
        "options": [
          {
            "label": "poster-h",
            "value": "poster-h"
          },
          {
            "label": "poster-v",
            "value": "poster-v"
          }
        ]
      },
      "ratio": {
        "label": "cover_ratio",
        "default": "default",
        "type": "text"
      },
      "empty_title": {
        "label": "empty_title",
        "default": "",
        "type": "text"
      },
      "empty_title_lang": {
        "label": "empty_title_lang",
        "default": "string_no_have",
        "type": "text"
      }
    }
  },
  {
    "id": "breadcrumb",
    "name": "面包屑",
    "category": "list",
    "kind": "nav",
    "palette": true,
    "props_schema": {
      "auto": {
        "label": "breadcrumb_auto",
        "default": true,
        "type": "switch"
      },
      "sep": {
        "label": "breadcrumb_sep",
        "default": "›",
        "type": "text"
      }
    }
  },
  {
    "id": "content_feed",
    "name": "列表 · 内容流",
    "category": "list",
    "kind": "content",
    "palette": true,
    "props_schema": {
      "bind": {
        "label": "bind",
        "default": "vod",
        "type": "select",
        "options": [
          {
            "label": "vod",
            "value": "vod"
          },
          {
            "label": "manga",
            "value": "manga"
          },
          {
            "label": "art",
            "value": "art"
          },
          {
            "label": "topic",
            "value": "topic"
          },
          {
            "label": "live",
            "value": "live"
          },
          {
            "label": "website",
            "value": "website"
          },
          {
            "label": "gbook",
            "value": "gbook"
          },
          {
            "label": "actor",
            "value": "actor"
          },
          {
            "label": "role",
            "value": "role"
          }
        ]
      },
      "title": {
        "label": "title",
        "default": "",
        "type": "text"
      },
      "render": {
        "label": "layout",
        "default": "grid",
        "type": "select",
        "options": [
          {
            "label": "grid",
            "value": "grid"
          },
          {
            "label": "slider",
            "value": "slider"
          },
          {
            "label": "filmstrip",
            "value": "filmstrip"
          }
        ]
      },
      "num": {
        "label": "count",
        "default": 12,
        "type": "number"
      },
      "type": {
        "label": "分类 ID",
        "default": 0,
        "type": "number"
      },
      "by": {
        "label": "sort",
        "default": "time",
        "type": "select",
        "options": [
          {
            "label": "time",
            "value": "time"
          },
          {
            "label": "hits",
            "value": "hits"
          },
          {
            "label": "hits_day",
            "value": "hits_day"
          },
          {
            "label": "hits_week",
            "value": "hits_week"
          },
          {
            "label": "hits_month",
            "value": "hits_month"
          },
          {
            "label": "score",
            "value": "score"
          }
        ]
      },
      "order": {
        "label": "order",
        "default": "desc",
        "type": "select",
        "options": [
          {
            "label": "desc",
            "value": "desc"
          },
          {
            "label": "asc",
            "value": "asc"
          }
        ]
      },
      "paging": {
        "label": "paging",
        "default": false,
        "type": "switch"
      },
      "pageurl": {
        "label": "pageurl",
        "default": "vod/show",
        "type": "text"
      },
      "relation": {
        "label": "relation",
        "default": false,
        "type": "switch"
      },
      "refresh": {
        "label": "refresh",
        "default": false,
        "type": "switch"
      },
      "card": {
        "label": "card",
        "default": "poster-h",
        "type": "select",
        "options": [
          {
            "label": "poster-h",
            "value": "poster-h"
          },
          {
            "label": "poster-v",
            "value": "poster-v"
          }
        ]
      },
      "ratio": {
        "label": "cover_ratio",
        "default": "default",
        "type": "text"
      }
    }
  },
  {
    "id": "filter_chips",
    "name": "分类筛选",
    "category": "list",
    "kind": "filter",
    "palette": true,
    "props_schema": {
      "flag": {
        "label": "filter_flag",
        "default": "show",
        "type": "select",
        "options": [
          {
            "label": "show",
            "value": "show"
          },
          {
            "label": "type",
            "value": "type"
          }
        ]
      }
    }
  },
  {
    "id": "live_list",
    "name": "直播列表",
    "category": "list",
    "kind": "content",
    "palette": false,
    "props_schema": {
      "num": {
        "label": "count",
        "default": 8,
        "type": "number"
      },
      "paging": {
        "label": "paging",
        "default": false,
        "type": "switch"
      },
      "pageurl": {
        "label": "pageurl",
        "default": "live/show",
        "type": "text"
      },
      "cate": {
        "label": "cate",
        "default": 0,
        "type": "number"
      },
      "card": {
        "label": "card",
        "default": "poster-h",
        "type": "select",
        "options": [
          {
            "label": "poster-h",
            "value": "poster-h"
          },
          {
            "label": "poster-v",
            "value": "poster-v"
          }
        ]
      },
      "ratio": {
        "label": "cover_ratio",
        "default": "default",
        "type": "text"
      }
    }
  },
  {
    "id": "manga_list",
    "name": "漫画列表",
    "category": "list",
    "kind": "content",
    "palette": false,
    "props_schema": {
      "num": {
        "label": "count",
        "default": 10,
        "type": "number"
      },
      "type": {
        "label": "分类 ID",
        "default": 0,
        "type": "number"
      },
      "by": {
        "label": "sort",
        "default": "time",
        "type": "select",
        "options": [
          {
            "label": "time",
            "value": "time"
          },
          {
            "label": "hits",
            "value": "hits"
          },
          {
            "label": "hits_day",
            "value": "hits_day"
          },
          {
            "label": "hits_week",
            "value": "hits_week"
          },
          {
            "label": "hits_month",
            "value": "hits_month"
          },
          {
            "label": "score",
            "value": "score"
          }
        ]
      },
      "order": {
        "label": "order",
        "default": "desc",
        "type": "select",
        "options": [
          {
            "label": "desc",
            "value": "desc"
          },
          {
            "label": "asc",
            "value": "asc"
          }
        ]
      },
      "render": {
        "label": "layout",
        "default": "grid",
        "type": "select",
        "options": [
          {
            "label": "grid",
            "value": "grid"
          },
          {
            "label": "slider",
            "value": "slider"
          }
        ]
      },
      "paging": {
        "label": "paging",
        "default": false,
        "type": "switch"
      },
      "pageurl": {
        "label": "pageurl",
        "default": "manga/show",
        "type": "text"
      },
      "card": {
        "label": "card",
        "default": "poster-v",
        "type": "select",
        "options": [
          {
            "label": "poster-h",
            "value": "poster-h"
          },
          {
            "label": "poster-v",
            "value": "poster-v"
          }
        ]
      },
      "ratio": {
        "label": "cover_ratio",
        "default": "3-4",
        "type": "text"
      },
      "empty_title": {
        "label": "empty_title",
        "default": "",
        "type": "text"
      },
      "empty_title_lang": {
        "label": "empty_title_lang",
        "default": "string_no_have",
        "type": "text"
      }
    }
  },
  {
    "id": "novel_home_dock",
    "name": "小说快捷入口",
    "category": "list",
    "kind": "content",
    "palette": true,
    "props_schema": {}
  },
  {
    "id": "role_list",
    "name": "角色列表",
    "category": "list",
    "kind": "content",
    "palette": false,
    "props_schema": {
      "num": {
        "label": "count",
        "default": 12,
        "type": "number"
      },
      "by": {
        "label": "sort",
        "default": "time",
        "type": "select",
        "options": [
          {
            "label": "time",
            "value": "time"
          },
          {
            "label": "hits",
            "value": "hits"
          },
          {
            "label": "hits_day",
            "value": "hits_day"
          },
          {
            "label": "hits_week",
            "value": "hits_week"
          },
          {
            "label": "hits_month",
            "value": "hits_month"
          },
          {
            "label": "score",
            "value": "score"
          }
        ]
      },
      "order": {
        "label": "order",
        "default": "desc",
        "type": "select",
        "options": [
          {
            "label": "desc",
            "value": "desc"
          },
          {
            "label": "asc",
            "value": "asc"
          }
        ]
      },
      "paging": {
        "label": "paging",
        "default": false,
        "type": "switch"
      },
      "pageurl": {
        "label": "pageurl",
        "default": "vod/show",
        "type": "text"
      }
    }
  },
  {
    "id": "topic_list",
    "name": "专题列表",
    "category": "list",
    "kind": "content",
    "palette": false,
    "props_schema": {
      "num": {
        "label": "count",
        "default": 8,
        "type": "number"
      },
      "by": {
        "label": "sort",
        "default": "hits",
        "type": "select",
        "options": [
          {
            "label": "time",
            "value": "time"
          },
          {
            "label": "hits",
            "value": "hits"
          },
          {
            "label": "hits_day",
            "value": "hits_day"
          },
          {
            "label": "hits_week",
            "value": "hits_week"
          },
          {
            "label": "hits_month",
            "value": "hits_month"
          },
          {
            "label": "score",
            "value": "score"
          }
        ]
      },
      "order": {
        "label": "order",
        "default": "desc",
        "type": "select",
        "options": [
          {
            "label": "desc",
            "value": "desc"
          },
          {
            "label": "asc",
            "value": "asc"
          }
        ]
      },
      "paging": {
        "label": "paging",
        "default": false,
        "type": "switch"
      },
      "pageurl": {
        "label": "pageurl",
        "default": "topic/index",
        "type": "text"
      },
      "card": {
        "label": "card",
        "default": "poster-h",
        "type": "select",
        "options": [
          {
            "label": "poster-h",
            "value": "poster-h"
          },
          {
            "label": "poster-v",
            "value": "poster-v"
          }
        ]
      },
      "ratio": {
        "label": "cover_ratio",
        "default": "default",
        "type": "text"
      }
    }
  },
  {
    "id": "vod_list",
    "name": "视频列表",
    "category": "list",
    "kind": "content",
    "palette": false,
    "props_schema": {
      "num": {
        "label": "count",
        "default": 12,
        "type": "number"
      },
      "type": {
        "label": "分类 ID",
        "default": 0,
        "type": "number"
      },
      "by": {
        "label": "sort",
        "default": "time",
        "type": "select",
        "options": [
          {
            "label": "time",
            "value": "time"
          },
          {
            "label": "hits",
            "value": "hits"
          },
          {
            "label": "hits_day",
            "value": "hits_day"
          },
          {
            "label": "hits_week",
            "value": "hits_week"
          },
          {
            "label": "hits_month",
            "value": "hits_month"
          },
          {
            "label": "score",
            "value": "score"
          }
        ]
      },
      "order": {
        "label": "order",
        "default": "desc",
        "type": "select",
        "options": [
          {
            "label": "desc",
            "value": "desc"
          },
          {
            "label": "asc",
            "value": "asc"
          }
        ]
      },
      "render": {
        "label": "layout",
        "default": "grid",
        "type": "select",
        "options": [
          {
            "label": "grid",
            "value": "grid"
          },
          {
            "label": "slider",
            "value": "slider"
          },
          {
            "label": "list",
            "value": "list"
          },
          {
            "label": "filmstrip",
            "value": "filmstrip"
          }
        ]
      },
      "paging": {
        "label": "paging",
        "default": false,
        "type": "switch"
      },
      "relation": {
        "label": "relation",
        "default": false,
        "type": "switch"
      },
      "pageurl": {
        "label": "pageurl",
        "default": "vod/show",
        "type": "text"
      },
      "time": {
        "label": "time_filter",
        "default": "",
        "type": "select",
        "options": [
          {
            "label": "",
            "value": ""
          },
          {
            "label": "today",
            "value": "today"
          }
        ]
      },
      "card": {
        "label": "card",
        "default": "poster-h",
        "type": "select",
        "options": [
          {
            "label": "poster-h",
            "value": "poster-h"
          },
          {
            "label": "poster-v",
            "value": "poster-v"
          }
        ]
      },
      "ratio": {
        "label": "cover_ratio",
        "default": "default",
        "type": "text"
      }
    }
  },
  {
    "id": "vod_list_np2",
    "name": "NP2 视频列表",
    "category": "list",
    "kind": "list",
    "palette": true,
    "props_schema": {
      "title": {
        "label": "title",
        "default": "热门推荐",
        "type": "text"
      },
      "title_mode": {
        "label": "title_mode",
        "default": "custom",
        "type": "select",
        "options": [
          {
            "label": "custom",
            "value": "custom"
          },
          {
            "label": "type_name",
            "value": "type_name"
          }
        ]
      },
      "icon": {
        "label": "icon",
        "default": "fire",
        "type": "select",
        "options": [
          {
            "label": "",
            "value": ""
          },
          {
            "label": "none",
            "value": "none"
          },
          {
            "label": "auto",
            "value": "auto"
          },
          {
            "label": "spark",
            "value": "spark"
          },
          {
            "label": "film",
            "value": "film"
          },
          {
            "label": "heart",
            "value": "heart"
          },
          {
            "label": "clapper",
            "value": "clapper"
          },
          {
            "label": "fire",
            "value": "fire"
          },
          {
            "label": "tv",
            "value": "tv"
          },
          {
            "label": "star",
            "value": "star"
          }
        ]
      },
      "layout": {
        "label": "layout",
        "default": "grid2",
        "type": "select",
        "options": [
          {
            "label": "grid2",
            "value": "grid2"
          },
          {
            "label": "hscroll",
            "value": "hscroll"
          },
          {
            "label": "cols3",
            "value": "cols3"
          }
        ]
      },
      "num": {
        "label": "count",
        "default": 12,
        "type": "number"
      },
      "by": {
        "label": "sort",
        "default": "hits",
        "type": "select",
        "options": [
          {
            "label": "time",
            "value": "time"
          },
          {
            "label": "hits",
            "value": "hits"
          },
          {
            "label": "hits_day",
            "value": "hits_day"
          },
          {
            "label": "hits_week",
            "value": "hits_week"
          },
          {
            "label": "hits_month",
            "value": "hits_month"
          },
          {
            "label": "score",
            "value": "score"
          }
        ]
      },
      "order": {
        "label": "order",
        "default": "desc",
        "type": "select",
        "options": [
          {
            "label": "desc",
            "value": "desc"
          },
          {
            "label": "asc",
            "value": "asc"
          }
        ]
      },
      "type_pick": {
        "label": "type_pick",
        "default": "all",
        "type": "select",
        "options": [
          {
            "label": "all",
            "value": "all"
          },
          {
            "label": "category",
            "value": "category"
          },
          {
            "label": "top_types",
            "value": "top_types"
          }
        ]
      },
      "type": {
        "label": "分类 ID",
        "default": 0,
        "type": "number"
      },
      "top_types_index": {
        "label": "top_types_index",
        "default": 1,
        "type": "number"
      },
      "show_shuffle": {
        "label": "show_shuffle",
        "default": true,
        "type": "switch"
      },
      "show_more": {
        "label": "show_more",
        "default": true,
        "type": "switch"
      }
    }
  },
  {
    "id": "website_list",
    "name": "网址列表",
    "category": "list",
    "kind": "content",
    "palette": false,
    "props_schema": {
      "type": {
        "label": "分类 ID",
        "default": 0,
        "type": "number"
      },
      "num": {
        "label": "count",
        "default": 8,
        "type": "number"
      },
      "by": {
        "label": "sort",
        "default": "hits",
        "type": "select",
        "options": [
          {
            "label": "time",
            "value": "time"
          },
          {
            "label": "hits",
            "value": "hits"
          },
          {
            "label": "hits_day",
            "value": "hits_day"
          },
          {
            "label": "hits_week",
            "value": "hits_week"
          },
          {
            "label": "hits_month",
            "value": "hits_month"
          },
          {
            "label": "score",
            "value": "score"
          }
        ]
      },
      "order": {
        "label": "order",
        "default": "desc",
        "type": "select",
        "options": [
          {
            "label": "desc",
            "value": "desc"
          },
          {
            "label": "asc",
            "value": "asc"
          }
        ]
      },
      "paging": {
        "label": "paging",
        "default": false,
        "type": "switch"
      },
      "pageurl": {
        "label": "pageurl",
        "default": "website/show",
        "type": "text"
      },
      "card": {
        "label": "card",
        "default": "poster-h",
        "type": "select",
        "options": [
          {
            "label": "poster-h",
            "value": "poster-h"
          },
          {
            "label": "poster-v",
            "value": "poster-v"
          }
        ]
      },
      "ratio": {
        "label": "cover_ratio",
        "default": "default",
        "type": "text"
      }
    }
  },
  {
    "id": "manga_home_rank",
    "name": "漫画排行榜",
    "category": "rank",
    "kind": "rank",
    "palette": false,
    "props_schema": {
      "title": {
        "label": "title",
        "default": "",
        "type": "text"
      },
      "num": {
        "label": "count",
        "default": 6,
        "type": "number"
      }
    }
  },
  {
    "id": "manga_home_rank_tags",
    "name": "漫画排行（标签胶囊）",
    "category": "rank",
    "kind": "rank",
    "palette": false,
    "props_schema": {
      "title": {
        "label": "title",
        "default": "",
        "type": "text"
      },
      "num": {
        "label": "count",
        "default": 6,
        "type": "number"
      }
    }
  },
  {
    "id": "novel_home_rank",
    "name": "小说必读榜",
    "category": "rank",
    "kind": "rank",
    "palette": false,
    "props_schema": {
      "title": {
        "label": "title",
        "default": "",
        "type": "text"
      },
      "num": {
        "label": "count",
        "default": 8,
        "type": "number"
      }
    }
  },
  {
    "id": "rank_card",
    "name": "排行卡片",
    "category": "rank",
    "kind": "rank",
    "palette": true,
    "props_schema": {
      "title": {
        "label": "title",
        "default": "",
        "type": "text"
      },
      "type": {
        "label": "分类 ID",
        "default": 0,
        "type": "number"
      },
      "num": {
        "label": "count",
        "default": 5,
        "type": "number"
      }
    }
  },
  {
    "id": "rank_feed",
    "name": "排行区块",
    "category": "rank",
    "kind": "rank",
    "palette": true,
    "props_schema": {
      "title": {
        "label": "title",
        "default": "",
        "type": "text"
      },
      "style": {
        "label": "rank_style",
        "default": "panel",
        "type": "select",
        "options": [
          {
            "label": "panel",
            "value": "panel"
          },
          {
            "label": "inline",
            "value": "inline"
          }
        ]
      },
      "type": {
        "label": "分类 ID",
        "default": 0,
        "type": "number"
      },
      "num": {
        "label": "count",
        "default": 10,
        "type": "number"
      },
      "period": {
        "label": "period",
        "default": "week",
        "type": "select",
        "options": [
          {
            "label": "day",
            "value": "day"
          },
          {
            "label": "week",
            "value": "week"
          },
          {
            "label": "month",
            "value": "month"
          },
          {
            "label": "all",
            "value": "all"
          }
        ]
      }
    }
  },
  {
    "id": "rank_inline",
    "name": "行内排行",
    "category": "rank",
    "kind": "rank",
    "palette": true,
    "props_schema": {
      "type": {
        "label": "分类 ID",
        "default": 0,
        "type": "number"
      },
      "num": {
        "label": "count",
        "default": 10,
        "type": "number"
      },
      "period": {
        "label": "period",
        "default": "week",
        "type": "select",
        "options": [
          {
            "label": "day",
            "value": "day"
          },
          {
            "label": "week",
            "value": "week"
          },
          {
            "label": "month",
            "value": "month"
          },
          {
            "label": "all",
            "value": "all"
          }
        ]
      }
    }
  },
  {
    "id": "rank_list",
    "name": "榜单面板",
    "category": "rank",
    "kind": "rank",
    "palette": true,
    "props_schema": {
      "title": {
        "label": "title",
        "default": "",
        "type": "text"
      },
      "type": {
        "label": "分类 ID",
        "default": 0,
        "type": "number"
      },
      "num": {
        "label": "count",
        "default": 5,
        "type": "number"
      },
      "period": {
        "label": "period",
        "default": "week",
        "type": "select",
        "options": [
          {
            "label": "day",
            "value": "day"
          },
          {
            "label": "week",
            "value": "week"
          },
          {
            "label": "month",
            "value": "month"
          },
          {
            "label": "all",
            "value": "all"
          }
        ]
      },
      "mid": {
        "label": "mid",
        "default": 1,
        "type": "select",
        "options": [
          {
            "label": "1",
            "value": "1"
          },
          {
            "label": "2",
            "value": "2"
          },
          {
            "label": "12",
            "value": "12"
          }
        ]
      }
    }
  }
] as PbKitItem[]

export const PB_KIT_BY_ID: Record<string, PbKitItem & { kind?: string; palette?: boolean }> = Object.fromEntries(
  PB_KIT_CATALOG.map((k) => [k.id, k as PbKitItem & { kind?: string; palette?: boolean }]),
)

export const PB_DEFAULT_HOME_BLOCKS: MockSeedBlock[] = [
  {
    "id": "seed_vod_carousel_0",
    "component": "vod_carousel",
    "label": "轮播 · 标准大图",
    "enabled": true,
    "props": {
      "bind": "vod",
      "type": 0,
      "num": 6,
      "by": "hits_month",
      "level": "9",
      "fill_by": "hits_month"
    }
  },
  {
    "id": "seed_section_1",
    "component": "section",
    "label": "分区容器",
    "enabled": true,
    "props": {
      "title": "热门推荐",
      "title_mode": "custom",
      "title_key": "",
      "icon": "",
      "variant": "plain",
      "more_url": "",
      "show_more": true,
      "head_sort": "",
      "sort_route": "show"
    }
  },
  {
    "id": "seed_vod_list_2",
    "component": "vod_list",
    "label": "视频列表",
    "enabled": true,
    "props": {
      "num": 12,
      "type": 0,
      "by": "time",
      "order": "desc",
      "render": "grid",
      "paging": false,
      "relation": false,
      "pageurl": "vod/show",
      "time": "",
      "card": "poster-h",
      "ratio": "default"
    }
  },
  {
    "id": "seed_rank_list_3",
    "component": "rank_list",
    "label": "榜单面板",
    "enabled": true,
    "props": {
      "title": "",
      "type": 0,
      "num": 5,
      "period": "week",
      "mid": 1
    }
  },
  {
    "id": "seed_topic_list_4",
    "component": "topic_list",
    "label": "专题列表",
    "enabled": true,
    "props": {
      "num": 8,
      "by": "hits",
      "order": "desc",
      "paging": false,
      "pageurl": "topic/index",
      "card": "poster-h",
      "ratio": "default"
    }
  }
]

export function kitMetaForComponent(componentId: string) {
  return PB_KIT_BY_ID[componentId]
}
