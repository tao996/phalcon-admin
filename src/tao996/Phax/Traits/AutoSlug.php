<?php

namespace Phax\Traits;

use Phax\Db\Transaction;
use Phax\Foundation\AppService;

/**
 * 为模型自动生成对外标识（默认 slug = <id>-<随机串>）。
 *
 * 用法：
 *
 * ```php
 * class Xxx extends BaseModel
 * {
 *     use \Phax\Traits\AutoSlug;
 *
 *     protected function slugConfig(): array
 *     {
 *         return ['prefix' => 'asg-', 'separator' => '-', 'random_bytes' => 10];
 *     }
 * }
 * ```
 *
 * 约定：
 * - 模型 `id` 必须是自增主键；`Phax\Mvc\Model::save()` 会在新增后回填 id；
 * - `save()` 在新增成功且标识字段为空时，用回填的 id + 随机串生成并写回；
 * - 对外查询统一用 `static::findBySlug($slug)`，内部 `WHERE id = ? AND slug = ?`，只走主键索引。
 *
 * 可配置项（在模型的 `slugConfig()` 里返回）：
 * - `field`         字段名，默认 `slug`（可改 uuid / code / external_id）
 * - `id_field`      主键字段名，默认 `id`
 * - `separator`     分隔符，默认 `-`
 * - `id_position`   主键位置：`prefix` / `suffix`，默认 `prefix`
 * - `encoding`      id 编码：`plain` / `base36` / `hex` / `aes`，默认 `plain`
 * - `prefix`        固定前缀，如 `asg-`
 * - `version`       格式版本，如 `v1`（用于 aes 密钥轮换）
 * - `random_bytes`  随机串字节数，默认 8（16 位 hex）
 * - `slug_key`      aes 加密密钥；未设置时回退到配置 `app.slugKey`
 */
trait AutoSlug
{
    /** 防止第二次 save 再次触发生成 */
    private bool $slugGenerating = false;

    /**
     * 模型可覆盖此方法调整 slug 格式， trait 内不声明同名字段以免属性冲突。
     *
     * @return array<string,mixed>
     */
    protected function slugConfig(): array
    {
        return [];
    }

    /**
     * 新增后自动生成对外标识。
     *
     * 两次写入必须在同一个事务里；调用方已有事务时直接复用，否则自建事务。
     */
    public function save(): bool
    {
        if ($this->slugGenerating) {
            return parent::save();
        }

        $idField = $this->slugSetting('id_field', 'id');
        $isNew = empty($this->{$idField});
        $db = $this->getWriteConnection();
        if ($db->isUnderTransaction()) {
            return $this->saveWithSlug($isNew);
        }

        $result = false;
        Transaction::db(function () use (&$result, $isNew): void {
            $result = $this->saveWithSlug($isNew);
        }, $db);
        return $result;
    }

    /**
     * 手工生成（数据回填 / 迁移脚本用）。
     */
    public function makeSlug(int $id): string
    {
        if ($id <= 0) {
            throw new \InvalidArgumentException('id must be a positive auto-increment key');
        }

        $idPart = $this->encodeSlugId($id);
        $random = bin2hex(random_bytes(max(4, (int)$this->slugSetting('random_bytes', 8))));
        $separator = (string)$this->slugSetting('separator', '-');
        $position = (string)$this->slugSetting('id_position', 'prefix');
        $core = $position === 'suffix'
            ? $random . $separator . $idPart
            : $idPart . $separator . $random;

        $prefix = '';
        $version = (string)$this->slugSetting('version', '');
        if ($version !== '') {
            $prefix .= $version . $separator;
        }
        $prefix .= (string)$this->slugSetting('prefix', '');

        return $prefix . $core;
    }

    /**
     * 解析对外标识，返回主键与随机串；格式不符返回 null。
     *
     * @return array{id:int,random:string}|null
     */
    public function parseSlug(string $slug): ?array
    {
        $rest = $slug;
        $separator = (string)$this->slugSetting('separator', '-');

        $version = (string)$this->slugSetting('version', '');
        if ($version !== '') {
            $versionPrefix = $version . $separator;
            if (!str_starts_with($rest, $versionPrefix)) {
                return null;
            }
            $rest = substr($rest, strlen($versionPrefix));
        }

        $prefix = (string)$this->slugSetting('prefix', '');
        if ($prefix !== '') {
            if (!str_starts_with($rest, $prefix)) {
                return null;
            }
            $rest = substr($rest, strlen($prefix));
        }

        $parts = explode($separator, $rest);
        if (count($parts) !== 2) {
            return null;
        }

        if ($this->slugSetting('id_position', 'prefix') === 'suffix') {
            $random = $parts[0];
            $idPart = $parts[1];
        } else {
            $idPart = $parts[0];
            $random = $parts[1];
        }

        if ($random === '' || !preg_match('/^[0-9a-f]+$/i', $random)) {
            return null;
        }

        $id = $this->decodeSlugId($idPart);
        if ($id === null || !hash_equals($this->encodeSlugId($id), $idPart)) {
            return null;
        }

        return ['id' => $id, 'random' => $random];
    }

    /**
     * 对外查询唯一入口：解析 id 后用主键 + 标识字段命中，不需要给标识字段建索引。
     */
    public static function findBySlug(string $slug): ?static
    {
        $proto = static::getObject();
        $parsed = $proto->parseSlug($slug);
        if ($parsed === null) {
            return null;
        }

        $idField = $proto->slugSetting('id_field', 'id');
        $slugField = $proto->slugSetting('field', 'slug');

        return static::findFirst([
            'conditions' => $idField . ' = :slug_id: AND ' . $slugField . ' = :slug_value:',
            'bind' => [
                'slug_id' => $parsed['id'],
                'slug_value' => $slug,
            ],
        ]);
    }

    private function saveWithSlug(bool $isNew): bool
    {
        $field = (string)$this->slugSetting('field', 'slug');
        $idField = (string)$this->slugSetting('id_field', 'id');

        $usedProvisional = false;
        if ($isNew && empty($this->{$field})) {
            // slug 列通常是 NOT NULL + UNIQUE，不能等插入后再从空值开始写；
            // 先放一个随机的临时值，插入拿到 id 后换成正式格式。
            $this->{$field} = $this->provisionalSlug();
            $usedProvisional = true;
        }

        $saved = parent::save();
        if (!$saved || !$isNew || !$usedProvisional) {
            return $saved;
        }

        $id = (int)$this->{$idField};
        if ($id <= 0) {
            // 主键未回填，保留临时标识，避免不可解析的 id-random。
            return true;
        }

        $this->slugGenerating = true;
        try {
            $this->{$field} = $this->makeSlug($id);
            return parent::save();
        } finally {
            $this->slugGenerating = false;
        }
    }

    /**
     * 插入前使用的临时唯一标识；只在 save() 内部短暂存在。
     */
    private function provisionalSlug(): string
    {
        $separator = (string)$this->slugSetting('separator', '-');
        $prefix = '';
        $version = (string)$this->slugSetting('version', '');
        if ($version !== '') {
            $prefix .= $version . $separator;
        }
        $prefix .= (string)$this->slugSetting('prefix', '');
        return $prefix . 'tmp-' . bin2hex(random_bytes(16));
    }

    private function slugSetting(string $key, mixed $default): mixed
    {
        $config = $this->slugConfig();
        return array_key_exists($key, $config) ? $config[$key] : $default;
    }

    private function encodeSlugId(int $id): string
    {
        return match ($this->slugSetting('encoding', 'plain')) {
            'base36' => $this->intToBase36($id),
            'hex' => dechex($id),
            'aes' => $this->encryptSlugId($id),
            default => (string)$id,
        };
    }

    private function decodeSlugId(string $value): ?int
    {
        return match ($this->slugSetting('encoding', 'plain')) {
            'base36' => $this->base36ToInt($value),
            'hex' => ctype_xdigit($value) ? (int)hexdec($value) : null,
            'aes' => $this->decryptSlugId($value),
            default => ctype_digit($value) ? (int)$value : null,
        };
    }

    private function encryptSlugId(int $id): string
    {
        // 固定 IV 让同一 id 得到确定性密文，才能解析回主键。
        // 安全性依赖模型的 slug_key（或回退的 app.slugKey）；需要轮换时用 version 区分新旧格式。
        $encrypted = openssl_encrypt(
            (string)$id,
            'aes-256-cbc',
            $this->slugEncryptionKey(),
            OPENSSL_RAW_DATA,
            str_repeat("\0", 16)
        );
        if ($encrypted === false) {
            throw new \RuntimeException('auto slug encryption failed');
        }
        // 用 hex 而不是 base64url：base64url 含 '-'，会和默认分隔符冲突。
        return bin2hex($encrypted);
    }

    private function decryptSlugId(string $value): ?int
    {
        if ($value === '' || !ctype_xdigit($value) || strlen($value) % 2 !== 0) {
            return null;
        }
        $raw = hex2bin($value);
        if ($raw === false) {
            return null;
        }
        $plain = openssl_decrypt(
            $raw,
            'aes-256-cbc',
            $this->slugEncryptionKey(),
            OPENSSL_RAW_DATA,
            str_repeat("\0", 16)
        );
        if ($plain === false || !ctype_digit($plain)) {
            return null;
        }
        return (int)$plain;
    }

    private function slugEncryptionKey(): string
    {
        // 模型可通过 slugConfig() 的 slug_key 指定自己的密钥；
        // 未指定时才回退到全局 app.slugKey，保持旧配置兼容。
        $key = (string)$this->slugSetting('slug_key', '');
        if ($key === '') {
            $key = AppService::config()->getString('app.slugKey', '');
        }
        if ($key === '') {
            throw new \RuntimeException(
                'slug_key in slugConfig() or app.slugKey is required when slug encoding is aes'
            );
        }
        return hash('sha256', $key, true);
    }

    private function intToBase36(int $number): string
    {
        $alphabet = '0123456789abcdefghijklmnopqrstuvwxyz';
        if ($number === 0) {
            return '0';
        }
        $result = '';
        while ($number > 0) {
            $result = $alphabet[$number % 36] . $result;
            $number = intdiv($number, 36);
        }
        return $result;
    }

    private function base36ToInt(string $value): ?int
    {
        $alphabet = '0123456789abcdefghijklmnopqrstuvwxyz';
        $value = strtolower($value);
        $result = 0;
        foreach (str_split($value) as $char) {
            $digit = strpos($alphabet, $char);
            if ($digit === false) {
                return null;
            }
            $result = $result * 36 + $digit;
        }
        return $result;
    }
}
