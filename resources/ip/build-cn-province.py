#!/usr/bin/env python3
"""从 v10 `extend/ip_limit/IpLocationQuery.php` 的 `$ipData` 生成 `cn-province.bin`。

用法：python3 build-cn-province.py <v10 的 IpLocationQuery.php> [输出路径]
格式：每条 9 字节，起始 IPv4（u32 大端）、结束 IPv4（u32 大端）、省份序号（u8，对应 IpRegionService::PROVINCES）。
要求源数据按起始地址升序且互不重叠（脚本校验，不满足即退出），二分查找才成立。
"""
import re
import struct
import sys

PROVINCES = ['AH', 'BJ', 'CQ', 'FJ', 'GD', 'GS', 'GX', 'GZ', 'HA', 'HE', 'HI', 'HK', 'HL', 'HN', 'HB', 'JL', 'JS',
             'JX', 'LN', 'MO', 'NM', 'NX', 'QH', 'SC', 'SD', 'SH', 'SN', 'SX', 'TJ', 'TW', 'XJ', 'XZ', 'YN', 'ZJ']

src = open(sys.argv[1], encoding='utf-8').read()
head = src.split('private $provinceMap', 1)[0]
all_rows = [(int(a, 16), int(b, 16), c) for a, b, c in re.findall(r'\[\s*0x([0-9A-Fa-f]+)\s*,\s*0x([0-9A-Fa-f]+)\s*,\s*"([A-Z]+)"\s*\]', head)]
for i, (a, b, c) in enumerate(all_rows):
    if a > b or (i and a <= all_rows[i - 1][1]):
        sys.exit('源数据不合规（未升序或重叠）：第 %d 行' % i)
# v10 的 `$provinceMap` 没有 UNK：这些段命中后返回空串，等价于「不在库内」，丢弃不改变任何查询结果（v10 源有 18 条）。
rows = [r for r in all_rows if r[2] in PROVINCES]
unknown = {r[2] for r in all_rows if r[2] not in PROVINCES}
if unknown - {'UNK'}:
    sys.exit('出现未知省份码：%s' % sorted(unknown))
print(len(all_rows) - len(rows), 'rows dropped (UNK)')
out = sys.argv[2] if len(sys.argv) > 2 else 'cn-province.bin'
with open(out, 'wb') as f:
    for a, b, c in rows:
        f.write(struct.pack('>IIB', a, b, PROVINCES.index(c)))
print(len(rows), 'rows ->', out)
