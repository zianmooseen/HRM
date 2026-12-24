<?php

namespace App\Models\Concerns;

use App\Services\Employees\OrganizationReferences;

trait ValidatesOrganizationReferences
{
    public function save(array $options = [])
    {
        $references = app(OrganizationReferences::class);
        if (! $references->needsValidation($this)) {
            return parent::save($options);
        }

        return $this->getConnection()->transaction(function () use ($references, $options) {
            $references->validateForSave($this);

            return parent::save($options);
        });
    }
}
