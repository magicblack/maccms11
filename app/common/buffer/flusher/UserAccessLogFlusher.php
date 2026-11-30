<?php

declare(strict_types=1);

namespace app\common\buffer\flusher;

use app\common\buffer\FlusherInterface;
use think\facade\Db;

/**
 * 前台风控日志刷写（阶段 7「用户与账号」计划任务包 7B v11 取舍 10）。
 *
 * 与 `SearchQueryLogFlusher` 同一模型：`user_access_log` 是逐条追加的日志表，
 * 不是累加计数，借道既有 counter 哈希——把一次登录/注册事件的全部维度编码
 * 进 `member`，`field` 固定用 `count` 记这个维度组合在本次刷写窗口内出现了
 * 多少次，刷写时按次数展开成对应行数 `INSERT`（不是 upsert，每一次登录/
 * 登录失败/注册都是独立一行）。写入端见
 * `UserAuthService::logAccess()`。
 *
 * **member 编码**：`"<action>|<user_id>|<ip>|<mid>|<rid>|<base64(user_name)>"`
 * 。同时兼容此前的旧 4 段格式
 * `"<action>|<user_id>|<ip>|<base64(user_name)>"`（发布瞬间缓冲里可能还有旧成员，按
 * `mid=0`、`rid=0` 处理），其它段数一律防御性丢弃。`action` 是
 * `login`/`login_fail`/`register`/`buy`，`user_id`/`mid`/`rid` 恒为数字、`ip` 是
 * `ClientIp::resolve()` 解析出的合法 IP 字符串，都不可能出现 `|`；`user_name` 是请求方
 * 提交的自由文本（尤其 `login_fail`，账号可能根本不存在，内容完全不受控），因此单独
 * base64 编码——base64 字母表不含 `|`，所以这里可以按 `|` 全量切分并严格校验段数。
 *
 * `mid`/`rid`（模块/内容 ID）：`buy` 事件写 v10 的模块数值（1 视频、2 文章、12 漫画）与内容
 * id，账号级事件（登录/注册）恒为 0；
 * `path` 恒写空字符串——`UserAuthService` 的方法签名里没有 `$request`，
 * 不为这一个展示字段引入额外参数；`ua`/`ua_hash`/`device`/`os`/`browser`
 * 恒写空字符串——仓库未引入任何 User-Agent 解析库、`UserAuthService` 的
 * 方法签名也没有 `$request` 可取原始 UA 字符串，本包不为这五列引入额外
 * 依赖，保留 schema 默认值，留给以后真的需要按设备/浏览器维度分析时再补。
 *
 * `ip` 恒写请求方真实来源 IP（`ClientIp::resolve()` 解析结果），`anonymized`
 * 恒写 0（阶段 7B 返工 P2，协调者裁定）：计划文档引用的"现有 IP 匿名化口径"
 * 在仓库里并不存在——检索不到任何模块对 IP 做脱敏/掩码处理的先例，本类不
 * 凭空发明一套。风控日志天然需要看到真实 IP 才能做账号+IP 维度的事后
 * 分析；过期清理与匿名化由 `user-access-log:prune` 及共用清理 Service
 * 执行，按留存窗口截断 IP、清空 UA 并将 `anonymized` 置 1。
 *
 * `created_at` 写的是刷写发生的时刻，不是真实登录/注册发生的时刻——与
 * `SearchQueryLogFlusher` 同一已知偏差（`CounterBuffer` 的 hIncrBy 计数模型
 * 本身就丢失了"哪一次 incr 具体发生在什么时候"这个信息），最大偏差约等于
 * `config.buffer.interval`（默认 60 秒）加队列排队延迟。
 */
final class UserAccessLogFlusher implements FlusherInterface
{
    public function name(): string
    {
        return 'user_access_log';
    }

    public function upsertChunk(array $rows): void
    {
        $now  = date('Y-m-d H:i:s');
        $data = [];

        foreach ($rows as $member => $fields) {
            $count = (int) ($fields['count'] ?? 0);
            if ($count <= 0) {
                continue;
            }

            $parts = explode('|', (string) $member);
            if (count($parts) === 4) {
                //  之前的旧格式：没有 mid/rid。
                [$action, $userIdRaw, $ip, $userNameEncoded] = $parts;
                $mid                                         = 0;
                $rid                                         = 0;
            } elseif (count($parts) === 6) {
                [$action, $userIdRaw, $ip, $midRaw, $ridRaw, $userNameEncoded] = $parts;
                $mid                                                           = (int) $midRaw;
                $rid                                                           = (int) $ridRaw;
            } else {
                // 不认识的 member 格式（理论不可达，只有 `UserAccessLogWriter` 会生成
                // member）：防御性丢弃，不落脏数据、不中断整个 chunk。
                continue;
            }

            $userName = base64_decode($userNameEncoded, true);
            $userName = is_string($userName) ? $userName : '';

            $row = [
                'user_id'    => (int) $userIdRaw,
                'user_name'  => mb_substr($userName, 0, 60),
                'action'     => mb_substr($action, 0, 20),
                'mid'        => $mid,
                'rid'        => $rid,
                'ip'         => mb_substr($ip, 0, 45),
                'ua'         => '',
                'ua_hash'    => '',
                'device'     => '',
                'os'         => '',
                'browser'    => '',
                'path'       => '',
                'anonymized' => 0,
                'created_at' => $now,
            ];

            for ($i = 0; $i < $count; $i++) {
                $data[] = $row;
            }
        }

        if ($data === []) {
            return;
        }

        Db::name('user_access_log')->insertAll($data);
    }
}
