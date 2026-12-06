<?php

use Phinx\Migration\AbstractMigration;

class LiberiaAddManageReportsPermission extends AbstractMigration
{
    public function up()
    {
        $this->execute("INSERT INTO permissions (name, description)
            VALUES ('Manage reports', 'Create, edit and delete saved reports in the Reporting module')");

        $this->execute("INSERT INTO `roles_permissions` (`role`, `permission`)
            VALUES ('admin', 'Manage reports')");
    }

    public function down()
    {
        $this->execute("DELETE FROM roles_permissions WHERE permission = 'Manage reports'");
        $this->execute("DELETE FROM permissions WHERE name = 'Manage reports'");
    }
}
