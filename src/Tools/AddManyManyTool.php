<?php

namespace FLXLabs\CmsMcp\Tools;

use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;
use SilverStripe\Versioned\Versioned;
use FLXLabs\CmsMcp\MCP\AbstractTool;
use FLXLabs\CmsMcp\MCP\ToolException;

class AddManyManyTool extends AbstractTool
{
    public function getName(): string
    {
        return 'add_many_many';
    }

    public function getDescription(): string
    {
        return 'Add existing records to a many_many or belongs_many_many relation on any MCP-exposed class. '
            . 'Pass the class name (from list_classes), the record ID, the relation name (e.g. "CategoryPages", '
            . '"Features", "Images"), and an array of record IDs to add. The IDs must belong to the relation\'s '
            . 'target class (see the "relations" block of list_fields). IDs that do not exist or that the acting '
            . 'member cannot view are reported as "skipped"; IDs already in the relation are reported as '
            . '"alreadyPresent" and left untouched, so the tool is idempotent. Relations with extra fields '
            . '(e.g. "Value" on Features, "SortOrder" on Downloads) are added with default extra-field values. '
            . 'For File/Image relations, prefer add_many_many_files. '
            . 'Writes to the draft stage only — call publish_record to make changes live.';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'class' => [
                    'type' => 'string',
                    'description' => 'A class returned by list_classes',
                ],
                'id' => [
                    'type' => 'integer',
                    'description' => 'Record ID',
                ],
                'relation' => [
                    'type' => 'string',
                    'description' => 'Name of the many_many or belongs_many_many relation, '
                        . 'e.g. "CategoryPages", "Features", "Images"',
                ],
                'ids' => [
                    'type' => 'array',
                    'description' => 'Array of record IDs to add to the relation. '
                        . 'Each ID must be a record of the relation\'s target class.',
                    'items' => ['type' => 'integer'],
                ],
            ],
            'required' => ['class', 'id', 'relation', 'ids'],
        ];
    }

    public function call(array $arguments, Member $actingMember): array
    {
        $class = $this->requireExposableClass($arguments);
        $id = $this->requireInt($arguments, 'id');
        $relation = $this->requireString($arguments, 'relation');
        $ids = $arguments['ids'] ?? [];

        if (!is_array($ids) || empty($ids)) {
            throw new ToolException('"ids" must be a non-empty array of integers');
        }

        // Validate the record
        $record = DataObject::get($class)->byID($id);
        if (!$record) {
            throw new ToolException("No $class record found with id $id");
        }

        if (!$record->canEdit($actingMember)) {
            throw new ToolException("Permission denied: cannot edit this $class record");
        }

        // Validate the relation is a many_many or belongs_many_many
        $manyMany = $this->getManyManyRelations($class);
        $belongsManyMany = $this->getBelongsManyManyRelations($class);
        $allRelations = array_merge($manyMany, $belongsManyMany);

        if (!isset($allRelations[$relation])) {
            throw new ToolException(
                "\"$relation\" is not a many_many or belongs_many_many relation on $class. "
                    . 'Valid many_many relations: ' . implode(', ', array_keys($manyMany))
                    . '. Valid belongs_many_many relations: ' . implode(', ', array_keys($belongsManyMany))
            );
        }

        // Resolve targets against the relation's data class and add them
        $relationList = $record->$relation();
        $targetClass = $relationList->dataClass;
        $existing = array_map('intval', $relationList->column('ID'));

        $added = [];
        $alreadyPresent = [];
        $skipped = [];

        foreach ($ids as $itemId) {
            $itemId = (int) $itemId;

            if (in_array($itemId, $existing, true)) {
                $alreadyPresent[] = $itemId;
                continue;
            }

            $item = $targetClass::get()->byID($itemId);
            if (!$item || !$item->exists()) {
                $skipped[] = ['id' => $itemId, 'reason' => "no $targetClass record with this id"];
                continue;
            }

            if (!$item->canView($actingMember)) {
                $skipped[] = ['id' => $itemId, 'reason' => 'permission denied'];
                continue;
            }

            $relationList->add($item);
            $existing[] = $itemId;
            $added[] = $itemId;
        }

        if ($added) {
            if ($record->hasExtension(Versioned::class)) {
                $record->writeToStage(Versioned::DRAFT);
            } else {
                $record->write();
            }
        }

        return $this->jsonResult([
            'class' => $class,
            'id' => $id,
            'relation' => $relation,
            'targetClass' => $targetClass,
            'added' => $added,
            'alreadyPresent' => $alreadyPresent,
            'skipped' => $skipped,
        ]);
    }

    /**
     * Get many_many relations for a class using reflection.
     */
    private function getManyManyRelations(string $class): array
    {
        $reflection = new \ReflectionClass($class);
        while ($reflection) {
            if ($reflection->hasProperty('many_many')) {
                $property = $reflection->getProperty('many_many');
                if ($property->isStatic()) {
                    $value = $property->getValue();
                    return is_array($value) ? $value : [];
                }
            }
            $reflection = $reflection->getParentClass();
        }
        return [];
    }

    /**
     * Get belongs_many_many relations for a class using reflection.
     */
    private function getBelongsManyManyRelations(string $class): array
    {
        $reflection = new \ReflectionClass($class);
        while ($reflection) {
            if ($reflection->hasProperty('belongs_many_many')) {
                $property = $reflection->getProperty('belongs_many_many');
                if ($property->isStatic()) {
                    $value = $property->getValue();
                    return is_array($value) ? $value : [];
                }
            }
            $reflection = $reflection->getParentClass();
        }
        return [];
    }
}
