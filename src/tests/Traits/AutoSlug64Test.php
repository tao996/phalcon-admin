<?php

namespace Tests\Traits;

use Phax\Foundation\AppService;
use Phax\Mvc\Model;
use Phax\Traits\AutoSlug64;
use PHPUnit\Framework\TestCase;

class Slug64DefaultModel extends Model
{
    use AutoSlug64;

    protected string $table = 'phpunit_auto_slug64';

    public int $id = 0;
    public string $slug = '';
    public string $title = '';
}

class Slug64ScatterModel extends Slug64DefaultModel
{
    protected function slug64Config(): array
    {
        return ['layout' => 1];
    }
}

/**
 * 验证 field 配置：标识写入 code 字段而不是 slug。
 */
class Slug64FieldModel extends Model
{
    use AutoSlug64;

    protected string $table = 'phpunit_auto_slug64_field';

    public int $id = 0;
    public string $code = '';
    public string $title = '';

    protected function slug64Config(): array
    {
        return ['field' => 'code'];
    }
}

class AutoSlug64Test extends TestCase
{
    /** 与 AutoSlug64::SCATTER_ID_POSITIONS 一致 */
    private const array SCATTER_ID_POSITIONS = [0, 5, 10, 16, 21, 26, 32, 37, 42, 48, 53, 58];

    protected function setUp(): void
    {
        // 同进程内前面的用例可能留下未回滚的事务（例如故意触发 beforeSave 异常的
        // QueryBuilderTest），会让当前连接的 SHOW TABLES 看不到新建表；先清掉。
        $connection = (new Slug64DefaultModel())->getWriteConnection();
        if ($connection->isUnderTransaction()) {
            $connection->rollback();
        }

        $pdo = AppService::pdo();
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS `phpunit_auto_slug64` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `slug` CHAR(64) NOT NULL DEFAULT "",
                `title` VARCHAR(64) NOT NULL DEFAULT "",
                PRIMARY KEY (`id`),
                UNIQUE KEY `uk_auto_slug64` (`slug`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS `phpunit_auto_slug64_field` (
                `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `code` CHAR(64) NOT NULL DEFAULT "",
                `title` VARCHAR(64) NOT NULL DEFAULT "",
                PRIMARY KEY (`id`),
                UNIQUE KEY `uk_auto_slug64_field` (`code`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        $pdo->exec('DELETE FROM `phpunit_auto_slug64`');
        $pdo->exec('DELETE FROM `phpunit_auto_slug64_field`');
    }

    protected function tearDown(): void
    {
        $connection = (new Slug64DefaultModel())->getWriteConnection();
        if ($connection->isUnderTransaction()) {
            $connection->rollback();
        }
        $pdo = AppService::pdo();
        $pdo->exec('DROP TABLE IF EXISTS `phpunit_auto_slug64`');
        $pdo->exec('DROP TABLE IF EXISTS `phpunit_auto_slug64_field`');
    }

    public function testContiguousLayoutFormatAndRoundTrip(): void
    {
        $model = new Slug64DefaultModel();

        // 默认 layout=0：id 段在 0..11，恒等编码（base32 定长）
        foreach ([1 => '000000000001', 35 => '000000000013'] as $id => $expected) {
            $slug = $model->makeSlug($id);
            $this->assertSame($expected, substr($slug, 0, 12));
            $this->assertSame($id, $model->parseSlug($slug)['id']);
        }

        foreach ([12345, 987654321, (1 << 40) + 7, (1 << 59)] as $id) {
            $slug = $model->makeSlug($id);

            $this->assertSame(64, strlen($slug));
            $this->assertMatchesRegularExpression('/^[0-9a-z]{64}$/', $slug);
            $this->assertStringNotContainsString('i', $slug);
            $this->assertStringNotContainsString('l', $slug);
            $this->assertStringNotContainsString('o', $slug);
            $this->assertStringNotContainsString('u', $slug);

            $parsed = $model->parseSlug($slug);
            $this->assertNotNull($parsed);
            $this->assertSame($id, $parsed['id']);
            $this->assertSame(48, strlen($parsed['random']));
            $this->assertTrue($model->isValidSlug($slug));
            $this->assertTrue(Slug64DefaultModel::checkSlug($slug));
        }
    }

    public function testRandomPartDiffersPerCall(): void
    {
        $model = new Slug64DefaultModel();
        $this->assertNotSame($model->makeSlug(1), $model->makeSlug(1));
    }

    public function testScatterLayoutPositionsAndRoundTrip(): void
    {
        $model = new Slug64ScatterModel();

        foreach ([1 => '000000000001', 35 => '000000000013'] as $id => $expected) {
            $slug = $model->makeSlug($id);

            $encoded = '';
            foreach (self::SCATTER_ID_POSITIONS as $position) {
                $encoded .= $slug[$position];
            }
            $this->assertSame($expected, $encoded);
            $this->assertSame($id, $model->parseSlug($slug)['id']);
            $this->assertSame(48, strlen($model->parseSlug($slug)['random']));
        }
    }

    public function testLayoutsRejectEachOther(): void
    {
        $contiguous = new Slug64DefaultModel();
        $scatter = new Slug64ScatterModel();

        $this->assertNull($scatter->parseSlug($contiguous->makeSlug(42)));
        $this->assertNull($contiguous->parseSlug($scatter->makeSlug(42)));
    }

    public function testChecksumCoversEveryPosition(): void
    {
        foreach ([new Slug64DefaultModel(), new Slug64ScatterModel()] as $model) {
            $slug = $model->makeSlug(123456789);
            for ($position = 0; $position < 64; $position++) {
                $tampered = $slug;
                $tampered[$position] = $tampered[$position] === 'z' ? '0' : 'z';
                // 同时改第二位，确保不会因 20 bit 校验码碰撞而偶发通过
                $second = ($position + 32) % 64;
                $tampered[$second] = $tampered[$second] === 'y' ? '1' : 'y';
                $this->assertNull(
                    $model->parseSlug($tampered),
                    get_class($model) . ' tampered position ' . $position
                );
            }
        }
    }

    public function testMalformedSlugsAreRejected(): void
    {
        $model = new Slug64DefaultModel();
        $valid = $model->makeSlug(7);

        $this->assertNull($model->parseSlug(''));
        $this->assertNull($model->parseSlug('abc'));
        $this->assertNull($model->parseSlug(substr($valid, 0, 63)));
        $this->assertNull($model->parseSlug($valid . '0'));
        $this->assertNull($model->parseSlug(strtoupper($valid)));
        $this->assertNull($model->parseSlug(str_repeat(' ', 64)));
        $this->assertFalse($model->isValidSlug('not-a-valid-slug'));
    }

    public function testInvalidLayoutIsRejected(): void
    {
        $model = new class extends Slug64DefaultModel {
            protected function slug64Config(): array
            {
                return ['layout' => 2];
            }
        };

        try {
            $model->makeSlug(1);
            $this->fail('layout=2 must throw');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('layout', $e->getMessage());
        }
    }

    public function testIdTooLargeIsRejected(): void
    {
        $model = new Slug64DefaultModel();

        try {
            $model->makeSlug(1 << 60);
            $this->fail('id beyond 60 bits must throw');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('does not fit', $e->getMessage());
        }
    }

    public function testSaveGeneratesSlugAndFindBySlugWorks(): void
    {
        $model = new Slug64DefaultModel();
        $model->title = 'test';
        $this->assertTrue($model->save());

        $this->assertGreaterThan(0, $model->id);
        $this->assertSame(64, strlen($model->slug));
        $this->assertSame($model->id, $model->parseSlug($model->slug)['id']);

        $found = Slug64DefaultModel::findBySlug($model->slug);
        $this->assertNotNull($found);
        $this->assertSame($model->id, $found->id);

        $tampered = $model->slug;
        $tampered[0] = $tampered[0] === 'z' ? '0' : 'z';
        $this->assertNull(Slug64DefaultModel::findBySlug($tampered));
    }

    public function testSaveKeepsExplicitSlugAndDoesNotRegenerateOnUpdate(): void
    {
        $model = new Slug64DefaultModel();
        $model->title = 'test';
        $model->slug = 'manual-slug';
        $this->assertTrue($model->save());
        $this->assertSame('manual-slug', $model->slug);

        $model->title = 'updated';
        $this->assertTrue($model->save());
        $this->assertSame('manual-slug', $model->slug);
    }

    public function testCustomFieldIsUsed(): void
    {
        $model = new Slug64FieldModel();
        $model->title = 'custom field';
        $this->assertTrue($model->save());

        $this->assertGreaterThan(0, $model->id);
        $this->assertSame(64, strlen($model->code));
        $this->assertSame($model->id, $model->parseSlug($model->code)['id']);

        $found = Slug64FieldModel::findBySlug($model->code);
        $this->assertNotNull($found);
        $this->assertSame($model->id, $found->id);
        $this->assertSame('custom field', $found->title);
    }

    public function testFindBySlugReturnsNullForUnparsableSlug(): void
    {
        $this->assertNull(Slug64DefaultModel::findBySlug('not-a-generated-slug'));
    }
}
