<?php

// 无状态铁律（规范第四章）：上传文件不得存节点本地磁盘，本地只做临时目录。
// 默认磁盘走 S3 兼容对象存储；FILESYSTEM_DRIVER 可切到 local，
// 但那只允许用于规范第六章 A 档「单机降级模式」，不是开发期的默认。

return [
    // 默认磁盘
    'default' => env('filesystem.driver', 's3'),
    // 磁盘列表
    'disks'   => [
        // S3 / MinIO 兼容对象存储——常规形态
        's3'    => [
            // think-filesystem 内置只有 Local 驱动，think\Manager::resolveClass()
            // 对含 `\` 的 type 直接当完整类名用，所以这里填驱动类全限定名
            // （2026-09-10 计划「think-filesystem 的 S3 驱动」）。
            'type'                    => \app\common\filesystem\driver\Aws::class,
            'key'                     => env('filesystem.s3_key', ''),
            'secret'                  => env('filesystem.s3_secret', ''),
            'region'                  => env('filesystem.s3_region', 'us-east-1'),
            'bucket'                  => env('filesystem.s3_bucket', 'cmsai'),
            'endpoint'                => env('filesystem.s3_endpoint', ''),
            // MinIO 必须开路径风格寻址，否则会走 bucket.host 形式的域名
            'use_path_style_endpoint' => (bool) env('filesystem.s3_path_style', true),
            'url'                     => env('filesystem.s3_url', ''),
            'read_timeout'            => (float) env('filesystem.s3_read_timeout', 15),
            'stall_timeout'           => env('filesystem.s3_stall_timeout', 5),
            // AWS 新建 bucket 默认禁用 ACL（BucketOwnerEnforced）时，对象级
            // ACL 操作会报错，需要把这里设为 private 并改用 bucket policy
            // 做公开读；仍然允许对象级 ACL 的 S3 兼容实现保持默认 public
            // 即可（审核第一轮第 2 条）。
            'visibility'              => env('filesystem.s3_visibility', 'public'),
        ],

        // 临时目录——仅供上传中转、解压等，落盘内容不得被当作权威副本
        'temp'  => [
            'type' => 'local',
            'root' => app()->getRuntimePath() . 'temp',
        ],

        // 单机降级模式专用（规范 6.1 A 档）。常规部署不要用它。
        'local' => [
            'type'       => 'local',
            'root'       => app()->getRootPath() . 'public/storage',
            'url'        => '/storage',
            'visibility' => 'public',
        ],

        // 测试专用（阶段 2B「影片核心」计划：物理删除影片时清理本站图片的
        // 用例需要一个可读写、带绝对 URL 前缀、与真实 s3/local 完全隔离的
        // 磁盘，断言「本站图片被删、外链图片不删」）。root 落在 runtime/
        // 下（已被 .gitignore 排除，无状态铁律的「临时目录除外」），不进
        // git、不占权威存储位置；生产代码不引用这个磁盘，只有测试会把
        // `filesystem.default` 临时切到这里。
        'test'  => [
            'type'       => 'local',
            'root'       => app()->getRuntimePath() . 'test-fake-disk',
            'url'        => 'http://fake-disk.test',
            'visibility' => 'public',
        ],
    ],
];
