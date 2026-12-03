<?php

namespace Phax\Traits;

use Phax\Db\Transaction;

/**
 * 为模型自动生成 64 位定长对外标识（对应 `CHAR(64)` 字段）。
 *
 * 结构（共 64 个字符，字符集为 Crockford base32 小写字母表）：
 * - 12 个字符：主键 `id` 的 base32 定长编码（60 bit 上限，明文，不做额外混淆）；
 * - 4  个字符：校验码（SHA-256 截断为 20 bit），解析时无需查库即可判断 slug 是否合法；
 * - 48 个字符：`random_bytes()` 生成的随机串。
 *
 * 两种布局（`slug64Config()` 的 `layout`）：
 * - `layout = 0`（默认，contiguous）：id 占 0..11，校验码占 12..15，随机占 16..63；
 * - `layout = 1`（scatter）：id 占 [0,5,10,16,21,26,32,37,42,48,53,58]，
 *   校验码占 [2,18,34,50]，其余位置随机。
 *
 * 生成流程是「先随机 64 位，再覆盖其中的 id 位和校验位」，因此整串看起来接近随机；
 * `findBySlug()` 只解析出 id 后走主键索引，不需要给 slug 建索引也能保证唯一命中。
 *
 * 用法：
 *
 * ```php
 * class Xxx extends BaseModel
 * {
 *     use \Phax\Traits\AutoSlug64;
 *
 *     protected function slug64Config(): array
 *     {
 *         return [
 *             'field' => 'slug', // 标识字段名，默认 slug
 *             'layout' => 1,     // 0=contiguous（默认），1=scatter
 *         ];
 *     }
 * }
 * ```
 *
 * 建表：
 *
 * ```sql
 * `slug` CHAR(64) NOT NULL DEFAULT '' COMMENT '对外标识'
 * ```
 *
 * 约定：
 * - 模型 `id` 必须是自增主键；`Phax\Mvc\Model::save()` 会在新增后回填 id；
 * - `save()` 在新增成功且标识字段为空时生成并写回；更新时不会重新生成；
 *   （slug 列通常是 NOT NULL，插入前会先写入一个 64 位随机临时值，拿到 id 后替换）
 * - `layout` 一旦修改，旧 slug 将无法通过校验，需要迁移数据或改用新字段；
 * - 校验码基于整串内容，只能发现损坏/格式错误，不防伪造（id 本身可从 slug 解析出来，
 *   slug 不是保密凭据）；
 * - 本 trait 与 `AutoSlug` 的方法同名，二选一，不要同时 `use`。
 */
trait AutoSlug64
{
    /** slug 总长度，固定对应 CHAR(64) */
    private const int SLUG_LENGTH = 64;

    /** Crockford base32 小写字母表（去掉 i/l/o/u，32 个字符 = 5 bit/字符） */
    private const string ALPHABET = '0123456789abcdefghjkmnpqrstvwxyz';

    /** 12 个 base32 字符 = 60 bit，正好能放进 PHP 64 位整数 */
    private const int ID_LENGTH = 12;

    private const int CHECKSUM_LENGTH = 4;

    private const int MAX_ID_BITS = 60;

    /** layout = 1 时 id 字符所在下标（数组顺序即 base32 的位序） */
    private const array SCATTER_ID_POSITIONS = [0, 5, 10, 16, 21, 26, 32, 37, 42, 48, 53, 58];

    /** layout = 1 时校验码字符所在下标 */
    private const array SCATTER_CHECKSUM_POSITIONS = [2, 18, 34, 50];

    /** 防止第二次 save 再次触发生成 */
    private bool $slug64Generating = false;

    /**
     * 模型可覆盖此方法调整字段名与布局；trait 内不声明同名字段以免属性冲突。
     *
     * @return array<string,mixed>
     */
    protected function slug64Config(): array
    {
        return [];
    }

    /**
     * 新增后自动生成 64 位对外标识。
     *
     * 两次写入必须在同一个事务里；调用方已有事务时直接复用，否则自建事务。
     */
    public function save(): bool
    {
        if ($this->slug64Generating) {
            return parent::save();
        }

        $isNew = empty($this->id);
        $db = $this->getWriteConnection();
        if ($db->isUnderTransaction()) {
            return $this->saveWithSlug64($isNew);
        }

        $result = false;
        Transaction::db(function () use (&$result, $isNew): void {
            $result = $this->saveWithSlug64($isNew);
        }, $db);
        return $result;
    }

    /**
     * 手工生成 slug（数据回填 / 迁移脚本用）。
     */
    public function makeSlug(int $id): string
    {
        if ($id <= 0) {
            throw new \InvalidArgumentException('id must be a positive auto-increment key');
        }
        if ($id >= (1 << self::MAX_ID_BITS)) {
            throw new \InvalidArgumentException(sprintf(
                'id %d does not fit into the %d-bit id segment of the slug',
                $id,
                self::MAX_ID_BITS
            ));
        }

        $layout = $this->slug64Layout();
        $chars = $this->slug64RandomChars(self::SLUG_LENGTH);
        $encodedId = $this->slug64EncodeBase32($id, self::ID_LENGTH);
        foreach ($layout['id'] as $index => $position) {
            $chars[$position] = $encodedId[$index];
        }

        return $this->slug64ApplyChecksum($chars, $layout);
    }

    /**
     * 解析对外标识，返回主键与随机串；格式或校验码不符返回 null。
     *
     * 校验码覆盖整串（含 id 位），因此篡改任意一位都会失败，且不需要查询数据库。
     *
     * @return array{id:int,random:string}|null
     */
    public function parseSlug(string $slug): ?array
    {
        if (strlen($slug) !== self::SLUG_LENGTH || strspn($slug, self::ALPHABET) !== self::SLUG_LENGTH) {
            return null;
        }

        $layout = $this->slug64Layout();
        if (!$this->slug64ChecksumMatches($slug, $layout)) {
            return null;
        }

        $encodedId = '';
        foreach ($layout['id'] as $position) {
            $encodedId .= $slug[$position];
        }
        $id = $this->slug64DecodeBase32($encodedId);
        if ($id === null || $id <= 0) {
            return null;
        }

        $random = '';
        for ($position = 0; $position < self::SLUG_LENGTH; $position++) {
            if (!$layout['used'][$position]) {
                $random .= $slug[$position];
            }
        }

        return ['id' => $id, 'random' => $random];
    }

    /**
     * 判断 slug 是否合法（格式 + 校验码 + id 可还原），不访问数据库。
     */
    public function isValidSlug(string $slug): bool
    {
        return $this->parseSlug($slug) !== null;
    }

    /**
     * 静态版本：`Model::checkSlug($slug)`，无需先实例化模型。
     */
    public static function checkSlug(string $slug): bool
    {
        return static::getObject()->parseSlug($slug) !== null;
    }

    /**
     * 对外查询唯一入口：先用校验码解析出 id，再用主键 + 标识字段命中，不需要给 slug 建索引。
     */
    public static function findBySlug(string $slug): ?static
    {
        $proto = static::getObject();
        $parsed = $proto->parseSlug($slug);
        if ($parsed === null) {
            return null;
        }

        $slugField = $proto->slug64Setting('field', 'slug');

        return static::findFirst([
            'conditions' => 'id = :slug_id: AND ' . $slugField . ' = :slug_value:',
            'bind' => [
                'slug_id' => $parsed['id'],
                'slug_value' => $slug,
            ],
        ]);
    }

    private function saveWithSlug64(bool $isNew): bool
    {
        $field = (string)$this->slug64Setting('field', 'slug');

        $usedProvisional = false;
        if ($isNew && empty($this->{$field})) {
            // slug 列通常是 NOT NULL + UNIQUE，不能等插入后再从空值开始写；
            // 先放一个 64 位随机临时值，插入拿到 id 后换成正式格式。
            $this->{$field} = $this->slug64RandomChars(self::SLUG_LENGTH);
            $usedProvisional = true;
        }

        $saved = parent::save();
        if (!$saved || !$isNew || !$usedProvisional) {
            return $saved;
        }

        $id = (int)$this->id;
        if ($id <= 0) {
            // 主键未回填，保留临时标识，避免写入不可解析的 slug。
            return true;
        }

        $this->slug64Generating = true;
        try {
            $this->{$field} = $this->makeSlug($id);
            return parent::save();
        } finally {
            $this->slug64Generating = false;
        }
    }

    /**
     * 解析当前布局：id 位 / 校验位 / 已占用位置。
     *
     * @return array{layout:int,id:int[],checksum:int[],used:bool[]}
     */
    private function slug64Layout(): array
    {
        $layout = $this->slug64Setting('layout', 0);
        if (is_string($layout) && ctype_digit($layout)) {
            $layout = (int)$layout;
        }
        if (!is_int($layout) || ($layout !== 0 && $layout !== 1)) {
            throw new \InvalidArgumentException('layout must be 0 (contiguous) or 1 (scatter)');
        }

        if ($layout === 0) {
            $idPositions = range(0, self::ID_LENGTH - 1);
            $checksumPositions = range(
                self::ID_LENGTH,
                self::ID_LENGTH + self::CHECKSUM_LENGTH - 1
            );
        } else {
            $idPositions = self::SCATTER_ID_POSITIONS;
            $checksumPositions = self::SCATTER_CHECKSUM_POSITIONS;
        }

        $used = array_fill(0, self::SLUG_LENGTH, false);
        foreach ([...$idPositions, ...$checksumPositions] as $position) {
            $used[$position] = true;
        }

        return [
            'layout' => $layout,
            'id' => $idPositions,
            'checksum' => $checksumPositions,
            'used' => $used,
        ];
    }

    /**
     * @param array{checksum:int[]} $layout
     */
    private function slug64ApplyChecksum(string $slug, array $layout): string
    {
        $checksum = $this->slug64Checksum($slug, $layout);
        foreach ($layout['checksum'] as $index => $position) {
            $slug[$position] = $checksum[$index];
        }

        return $slug;
    }

    /**
     * @param array{checksum:int[]} $layout
     */
    private function slug64ChecksumMatches(string $slug, array $layout): bool
    {
        $given = '';
        foreach ($layout['checksum'] as $position) {
            $given .= $slug[$position];
        }

        return hash_equals($this->slug64Checksum($slug, $layout), $given);
    }

    /**
     * 校验码覆盖整串：先把校验位替换成固定字符，再取 SHA-256 的高 20 bit。
     *
     * @param array{layout:int,checksum:int[]} $layout
     */
    private function slug64Checksum(string $slug, array $layout): string
    {
        $payload = $slug;
        foreach ($layout['checksum'] as $position) {
            $payload[$position] = self::ALPHABET[0];
        }

        $raw = hash('sha256', 'phax-auto-slug64|' . $layout['layout'] . '|' . $payload, true);
        $value = (ord($raw[0]) << 12) | (ord($raw[1]) << 4) | (ord($raw[2]) >> 4);

        return $this->slug64EncodeBase32($value, self::CHECKSUM_LENGTH);
    }

    private function slug64EncodeBase32(int $value, int $length): string
    {
        $encoded = '';
        for ($index = 0; $index < $length; $index++) {
            $encoded = self::ALPHABET[$value % 32] . $encoded;
            $value = intdiv($value, 32);
        }

        return $encoded;
    }

    private function slug64DecodeBase32(string $encoded): ?int
    {
        $value = 0;
        $length = strlen($encoded);
        for ($index = 0; $index < $length; $index++) {
            $digit = strpos(self::ALPHABET, $encoded[$index]);
            if ($digit === false) {
                return null;
            }
            $value = $value * 32 + $digit;
        }

        return $value;
    }

    /**
     * 生成随机串；256 是 32 的整数倍，低 5 位不会有取模偏差。
     */
    private function slug64RandomChars(int $length): string
    {
        $bytes = random_bytes($length);
        $chars = '';
        for ($index = 0; $index < $length; $index++) {
            $chars .= self::ALPHABET[ord($bytes[$index]) & 31];
        }

        return $chars;
    }

    /**
     * @return array<string,mixed>
     */
    private function slug64Setting(string $key, mixed $default): mixed
    {
        $config = $this->slug64Config();

        return array_key_exists($key, $config) ? $config[$key] : $default;
    }
}
