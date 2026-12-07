<?php

use Phalcon\Db\Column;
use Phalcon\Db\Index;
use Phalcon\Migrations\Mvc\Model\Migration;

/**
 * tao_open_order 增加 Google Play 购买凭证（用于 RTDN 通知定位订单）。
 *
 * 手动执行（未运行 migration 时）：
 * ALTER TABLE tao_open_order
 *   ADD COLUMN purchase_token VARCHAR(255) NOT NULL DEFAULT '' AFTER transaction_id,
 *   ADD INDEX idx_purchase_token (purchase_token);
 *
 * Class TaoOpenOrderMigration_102
 */
class TaoOpenOrderMigration_102 extends Migration
{
    /**
     * @throws \Exception
     */
    public function up(): void
    {
        $connection = $this->getConnection();
        $connection->addColumn('tao_open_order', null, new Column('purchase_token', [
            'type' => Column::TYPE_VARCHAR,
            'default' => '',
            'notNull' => true,
            'size' => 255,
            'comment' => 'Google Play 购买凭证 / App Store 凭证',
            'after' => 'transaction_id',
        ]));
        $connection->addIndex('tao_open_order', null, new Index(
            'idx_purchase_token',
            ['purchase_token'],
            'INDEX'
        ));
    }

    /**
     * @throws \Exception
     */
    public function down(): void
    {
        $connection = $this->getConnection();
        $connection->dropIndex('tao_open_order', null, 'idx_purchase_token');
        $connection->dropColumn('tao_open_order', 'purchase_token');
    }
}
