<?php

declare(strict_types=1);

namespace App\Migrations\Mysql;

use App\Enum\DatumTypeEnum;
use App\Service\SearchNormalizer;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230110309 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '[Mysql] Convert choice list values and choices stored as JSON objects to JSON arrays.';
    }

    public function up(Schema $schema): void
    {
        $this->skipIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Mysql or Mariadb migration only. Skipped.');

        $data = $this->connection->createQueryBuilder()
            ->select('id, value')
            ->from('koi_datum')
            ->where('type = :type')
            ->andWhere('value LIKE :object')
            ->setParameter('type', DatumTypeEnum::TYPE_CHOICE_LIST)
            ->setParameter('object', '{%')
            ->executeQuery()
            ->fetchAllAssociative()
        ;
        foreach ($data as $datum) {
            $decodedValue = json_decode($datum['value'], true);
            if (!\is_array($decodedValue)) {
                continue;
            }

            $value = json_encode(array_values($decodedValue), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
            $this->addSql('UPDATE koi_datum SET value = ?, normalized_value = ? WHERE id = ?', [$value, SearchNormalizer::normalizeList($value), $datum['id']]);
        }

        $choiceLists = $this->connection->createQueryBuilder()->select('id, choices')->from('koi_choice_list')->executeQuery()->fetchAllAssociative();
        foreach ($choiceLists as $choiceList) {
            $choices = json_decode($choiceList['choices'], true);
            if (\is_array($choices) && !array_is_list($choices)) {
                $this->addSql('UPDATE koi_choice_list SET choices = ? WHERE id = ?', [json_encode(array_values($choices)), $choiceList['id']]);
            }
        }
    }

    public function down(Schema $schema): void
    {
        $this->skipIf(true, 'Always move forward.');
    }
}
