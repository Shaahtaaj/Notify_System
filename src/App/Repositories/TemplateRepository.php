<?php
declare(strict_types=1);

namespace App\Repositories;

use PDO;

class TemplateRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function getActiveTemplates(): array
    {
        $statement = $this->pdo->query(
            'SELECT
                id,
                template_key,
                template_name,
                notification_type,
                message_body
             FROM sms_templates
             WHERE is_active = 1
             ORDER BY template_name ASC'
        );

        return $statement->fetchAll();
    }
}
