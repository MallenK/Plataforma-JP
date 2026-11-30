<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Días y horarios cerrados de la academia (festivos, vacaciones…).
 *
 * Una fila = un tramo cerrado de un día. start_time y end_time a NULL = todo el día.
 * end_time '00:00' = hasta medianoche (misma convención que las clases).
 * Reabrir NO borra: se rellena reopened_at («nada se borra»).
 *
 * created_by / reopened_by sin FK: users.id es INT con signo y solo se usan para auditoría.
 */
class ClosedPeriods extends Migration
{
    public function up()
    {
        if ($this->db->tableExists('closed_periods')) {
            return;
        }

        $this->forge->addField([
            'id'          => ['type' => 'INT', 'constraint' => 11, 'unsigned' => true, 'auto_increment' => true],
            'closed_date' => ['type' => 'DATE'],
            'start_time'  => ['type' => 'TIME', 'null' => true],
            'end_time'    => ['type' => 'TIME', 'null' => true],
            'reason'      => ['type' => 'VARCHAR', 'constraint' => 150, 'null' => true],
            'created_by'  => ['type' => 'INT', 'constraint' => 11, 'null' => true],
            'created_at'  => ['type' => 'DATETIME', 'null' => true],
            'reopened_by' => ['type' => 'INT', 'constraint' => 11, 'null' => true],
            'reopened_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $this->forge->addKey('id', true);
        $this->forge->addKey('closed_date');
        $this->forge->createTable('closed_periods', true);
    }

    public function down()
    {
        $this->forge->dropTable('closed_periods', true);
    }
}
