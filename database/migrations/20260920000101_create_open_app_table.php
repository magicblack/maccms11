<?php

declare(strict_types=1);

use think\migration\Migrator;

/**
 * 第三方应用凭据表（阶段 15「API 平台」计划任务包 15A「应用凭据」，
 * v11 取舍 2/6/7）。15B（签名鉴权）/15C（配额限流）/15D（对外端点编排）
 * 都建在本表之上。
 *
 * **取舍 2（secret 存储形态，见 `docs/contracts/open-api.md`「secret 生命
 * 周期与掩码规则」一节完整分析）**：全仓核实（`.example.env`/`config/`/
 * 全局搜 `openssl_encrypt`/`Crypt::`）不存在任何应用级加密密钥基础设施
 * （`.env` 没有 `APP_KEY`/`ENCRYPT_KEY` 一类的键，唯一的 `openssl_encrypt`
 * 用例是 `WebPushEncryptor`，用的是每条消息用 ECDH 现算的临时密钥，不是
 * 应用级常驻密钥）。引入一个只为本表服务的加密密钥管理流程（生成、轮换、
 * 备份、`.env` 分发到多节点）在当前运维现状下无法确保，因此选择计划原文
 * 给出的退回方案：`app_secret` 明文落库，读取接口一律用
 * `app\common\util\SecretMask` 掩码回显（8C/8E 裁定的既有范式，
 * `ExtProviderService`/`ConfigService::getForAdmin()` 同一处理方式），
 * `reset-secret` 后旧值原地被新值覆盖、立即失效。风险：DB 层面能读到明文
 * 的操作者（如直接查库）可以拿到真实 secret；这与仓库内
 * `ext_provider.conf.appkey`/`collect.appkey` 等既有出站凭据的风险等级
 * 一致，不是本表独有的新风险敞口。
 *
 * **取舍 6（scope 默认最小）**：`scope` 落 JSON 数组列而不是关联表——当前
 * scope 白名单只有个位数取值（见 `app\common\service\openapi\OpenAppScope`），
 * 15B 每次鉴权都要读取，JSON 内嵌进本行意味着一次主键查询/一条缓存记录
 * 就能拿到鉴权所需的全部信息（id/status/scope/quota），不需要再 JOIN
 * 一张关联表；scope 集合也不需要独立的关系型查询能力（"有哪些应用拥有
 * scope X" 是极少发生的运营排查场景，真要用 `JSON_CONTAINS` 也能做）。
 * 新建应用默认写入 `["content:read"]`（只读），写 scope
 * （如 `content:ingest`）必须站长在创建/更新时显式勾选，服务层强制
 * （`OpenAppService::DEFAULT_SCOPES`），不依赖这条 DEFAULT 常量表达式
 * （MySQL 5.7 与部分 8.x 配置对 JSON 列的字面量 DEFAULT 支持不稳定，
 * 默认值统一由应用层写死，列上不设 DEFAULT）。
 *
 * **取舍 7（禁用立即生效）**：不在本表加任何缓存相关列——精确失效走
 * `OpenAppCredentialCache`（以 `open_app.id` 为 key 的 Valkey 项，状态/
 * scope/secret 变更时直接删除对应 key，不等 TTL 自然过期，见该类
 * PHPDoc）。
 *
 * 不加外键（与全仓库既有风格一致）。
 */
final class CreateOpenAppTable extends Migrator
{
    public function change(): void
    {
        $this->table('open_app', ['id' => false, 'primary_key' => 'id', 'engine' => 'InnoDB', 'collation' => 'utf8mb4_0900_ai_ci', 'comment' => '第三方应用凭据（阶段 15 API 平台）'])
            ->addColumn('id', 'biginteger', ['signed' => false, 'null' => false, 'identity' => true, 'comment' => '应用 ID'])
            ->addColumn('name', 'string', ['limit' => 80, 'null' => false, 'comment' => '应用名称'])
            ->addColumn('app_key', 'string', ['limit' => 64, 'null' => false, 'comment' => '对外公开标识，客户端请求头 X-App-Key 携带，创建后不可修改'])
            ->addColumn('app_secret', 'string', ['limit' => 128, 'null' => false, 'comment' => '密钥，取舍 2：明文落库，读取接口一律经 SecretMask 掩码回显'])
            ->addColumn('status', 'tinyinteger', ['signed' => false, 'null' => false, 'default' => 1, 'comment' => '状态 0=禁用 1=启用'])
            ->addColumn('scope', 'text', ['null' => false, 'comment' => 'JSON 数组，取舍 6：应用能调用的对外端点权限，默认仅 ["content:read"]'])
            ->addColumn('daily_quota', 'integer', ['signed' => false, 'null' => false, 'default' => 10000, 'comment' => '日调用配额（15C 消费，0 表示不限）'])
            ->addColumn('remark', 'string', ['limit' => 255, 'null' => false, 'default' => '', 'comment' => '备注'])
            ->addColumn('last_called_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最后一次被调用的时间（15B/15D 消费方更新）'])
            ->addColumn('created_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '创建时间'])
            ->addColumn('updated_at', 'datetime', ['null' => true, 'default' => null, 'comment' => '最后更新时间'])
            ->addIndex(['app_key'], ['name' => 'idx_app_key', 'unique' => true])
            ->addIndex(['status'], ['name' => 'idx_status'])
            ->create();
    }
}
