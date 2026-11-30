<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 批量数据操作任务表（阶段 12「后台管理全集」计划任务包 12E「批量数据
 * 操作」，v11 取舍 5）：`POST /admin/data-replace`（通用字段文字替换）与
 * `POST /admin/batch-player`（播放源 player/server 标识替换）共用同一张
 * 状态机表，`kind` 区分两种任务——与 12D `db_backup_task` 用 `type` 区分
 * 备份/还原是同一种写法（不另起一套）。
 *
 * 状态机（`status`）：0=queued（已登记，等待队列 `data.replace` 消费）
 * 1=running（worker 正在处理）2=done（成功）3=failed（失败，见
 * `error_message`）。出队时的裁决同样走三态 `claim()`
 * （`app\common\service\database\ClaimOutcome`，直接复用 12D 的枚举，
 * 语义完全通用：不需要为同一个"queued/running/done-or-failed"三态裁决
 * 再造一个同构的枚举）。
 *
 * `search_value`/`replace_value` 用 `text` 而非 `string`：白名单允许的
 * 字段里 `art.jump_url` 等虽然本身不长，但 `search_value` 是"要查找的
 * 子串"，理论上可以等于整个字段值（`pic`/`pic_original` 上限 1024），
 * `string` 的默认 255 限制会截断合法输入。
 *
 * `fingerprint` 是 sha256 十六进制（64 字符）：覆盖预览时刻匹配到的
 * 那批行的 id + 当前字段内容（不是只覆盖行数或 id 集合——只覆盖 id
 * 集合的话，内容被改了指纹却不变，挡不住"预览之后、提交之前数据已经
 * 变了"这个场景，这是 v11 取舍 5 的可验证判据）。提交执行时按相同条件
 * 重新计算一次指纹，`hash_equals()` 比对不一致直接 409（不创建任何
 * 任务行、不改动任何数据，与 12D 还原校验和不一致的处理方式一致，
 * 但 HTTP 状态码不同——还原的校验和不一致是"客户端没有先查一次最新
 * 校验和"，422；这里是"数据在预览之后被并发修改"，是资源状态冲突，
 * 409 更贴切）。
 *
 * 原值记录见 `data_replace_task_row`：**只在任务第一次真正执行时写入
 * （`ClaimOutcome::ClaimedFresh`），队列重投（`ClaimOutcome::
 * RecoveredFromCrash`）绝不重新执行、也绝不覆盖已经写入的原值**——
 * `DataReplaceJob` 对 `RecoveredFromCrash` 的处理与 12D `RestoreJob`
 * 完全一致（直接标记失败，交给人工重新预览/提交），不是"备份那种可以
 * 安全重来一遍"的任务类型：批量替换的原值记录一旦被第二次执行覆盖，
 * 人工回溯这个取舍就彻底失效了（v11 取舍 5 明确不做自动回滚，原值记录
 * 是唯一的回溯依据，不能被污染）。
 *
 * **独立审核第一轮返工项 1（锁范围）**：`execute()` 不再对整个匹配谓词
 * 做一次大事务 `SELECT ... FOR UPDATE`（无索引字段全表扫描会锁住扫描到
 * 的每一行，不只是命中替换的那些行，详见
 * `docs/contracts/admin-data-replace.md`「取舍 1 的落地」一节的锁范围
 * 说明）。改为：阶段一用不加锁的普通 SELECT 拿到命中 id 列表与当时的
 * 字段值，阶段二按固定块大小把 id 列表分块，每块各自一个事务、按主键
 * `WHERE id IN (...)` 加锁（纯主键查找，不扫描、不会波及无关行），
 * 复核字段当前值是否仍等于阶段一读到的值——仍相等才写快照 + 执行替换
 * （`data_replace_task_row.status=0`），已经不相等则跳过不替换，原值与
 * 复核时的当前值都记进快照（`status=1`，`current_value`）。**因此原来
 * 「整体回滚」的承诺不再成立**：可能出现「前 N 块已提交、第 N+1 块失败」
 * 的部分执行——这与本包取舍 5「记录原值供人工回溯、不做自动回滚」是
 * 同一哲学的延伸，见服务类 `DataReplaceTaskService::execute()` 文档与
 * 契约「已知限制」。命中行数超限的检查仍然发生在阶段一、任何分块写入
 * 之前，这一种失败依然是"什么都没执行"。
 *
 * 不加外键（与全仓库既有风格一致）。
 */
final class CreateDataReplaceTaskTables extends Migrator
{
    public function change(): void
    {
        $this->table('data_replace_task', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '批量数据替换/批量播放源替换任务（状态机 + 替换条件 + 指纹）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '任务 ID'])
            ->addColumn('kind', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '任务种类 0=data_replace（通用字段替换）1=batch_player（播放源 player/server 替换）'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '任务状态 0=queued 1=running 2=done 3=failed'])
            ->addColumn('table_name', 'string', ['limit' => 64, 'null' => false, 'default' => '', 'comment' => '目标表名（服务端白名单校验后落库，不是原样信任请求字符串）'])
            ->addColumn('field_name', 'string', ['limit' => 64, 'null' => false, 'default' => '', 'comment' => '目标字段名（同上，白名单校验后落库）'])
            ->addColumn('match_mode', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '匹配方式 0=exact（整值相等，batch_player 固定用这个）1=contains（子串包含，data_replace 用）'])
            ->addColumn('search_value', 'text', ['null' => false, 'comment' => '要查找的原值/子串'])
            ->addColumn('replace_value', 'text', ['null' => false, 'comment' => '替换成的新值'])
            ->addColumn('fingerprint', 'string', ['limit' => 64, 'null' => false, 'default' => '', 'comment' => '提交时校验通过的指纹（sha256 十六进制），留痕供审计'])
            ->addColumn('matched_count', 'integer', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '提交/执行时命中的行数（execute() 阶段一现查得到，写入即视为最终值，不因分块执行而变化）'])
            ->addColumn('replaced_count', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '实际执行时发生了变化的行数（可能小于 matched_count：新旧值恰好相同、或该行被跳过的不计入）。独立审核第一轮返工项 1：分块执行时每块提交后立即累加写入，任务中途失败时这个数字反映"已经真正落地"的行数，不是只有全部完成才写'])
            ->addColumn('skipped_count', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '独立审核第一轮返工项 1 新增：阶段一（预览用普通 SELECT）到阶段二（分块 SELECT ... FOR UPDATE 复核）之间，内容已经被别的写入改动、因此被跳过未替换的行数——跳过是为了不用陈旧值静默覆盖当前数据，具体是哪些行见 data_replace_task_row.status'])
            ->addColumn('error_message', 'text', ['null' => true, 'default' => null, 'comment' => '失败原因'])
            ->addColumn('created_by', 'integer', ['signed' => false, 'null' => true, 'default' => null, 'comment' => '发起该任务的管理员 ID -> admin.id（审计用途，软引用，不加外键）'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '登记时间'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最后更新时间'])
            ->addColumn('started_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '开始处理时间'])
            ->addColumn('finished_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '结束时间（成功或失败）'])
            ->addIndex(['status'], ['name' => 'idx_status'])
            ->addIndex(['kind', 'created_at'], ['name' => 'idx_kind_created'])
            ->create();

        $this->table('data_replace_task_row', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '批量替换原值快照（v11 取舍 5：不做自动回滚，原值记录是人工回溯的唯一依据）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '快照行 ID'])
            ->addColumn('task_id', 'biginteger', ['signed' => false, 'null' => false, 'comment' => '所属任务 -> data_replace_task.id'])
            ->addColumn('row_id', 'biginteger', ['signed' => false, 'null' => false, 'comment' => '目标表被替换/被跳过那一行的主键值'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 0, 'comment' => '独立审核第一轮返工项 1 新增：0=replaced（已替换）1=skipped（阶段二复核发现内容与阶段一不一致，跳过未替换）'])
            ->addColumn('old_value', 'text', ['null' => true, 'default' => null, 'comment' => '阶段一（预览时读到）的原值；replaced 行的替换前原值即为此值经阶段二复核确认未变后的值'])
            ->addColumn('current_value', 'text', ['null' => true, 'default' => null, 'comment' => '独立审核第一轮返工项 1 新增：仅 status=skipped 时有意义，记录阶段二复核时读到的当前值，供人工判断"改成了什么"；replaced 行恒为 NULL（新值可由 old_value + 任务的 replace_value/match_mode 推得，不重复存）'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '写入时间（等于该行所属分块提交执行的时间）'])
            ->addIndex(['task_id'], ['name' => 'idx_task'])
            ->create();
    }
}
