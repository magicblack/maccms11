# 拼音字表

`pinyin.dat` 原样取自 maccms v10 仓库 `static/data/pinyin.dat`（sha1 `0a74ee00fda54b5b4c84da5d6276f85fd949d56e`，
`static_new/data/pinyin.dat` 与它逐字节相同）。maccms v10 依 Apache License, Version 2.0 发布
（<http://www.apache.org/licenses/LICENSE-2.0>），本文件沿用同一许可，不附加任何担保。

格式：`拼音:字,字,字|拼音:字,…`，共 25961 字。用途：`app\common\util\Pinyin::get()` 生成内容与分类的 `en`，
读音照 v10。
