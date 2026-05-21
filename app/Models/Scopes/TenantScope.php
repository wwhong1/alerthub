<?php

namespace App\Models\Scopes;

use App\Exceptions\UnresolvableTenantException;
use App\Models\Organization;
use App\Models\Project;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

class TenantScope implements Scope
{
    /**
     * Apply the scope to a given Eloquent query builder.
     *
     * @throws UnresolvableTenantException
     */
    public function apply(Builder $builder, Model $model): void
    {
        if (!app()->bound(Organization::class)) {
            throw new UnresolvableTenantException('No Organization bound in container.');
        }

        $organization = app(Organization::class);

        $table = $model->getTable();

        if ($table === 'projects') {
            // Direct relationship: projects.organization_id = ?
            $builder->where('projects.organization_id', $organization->id);
        } else {
            // Nested relationship: WHERE project_id IN (SELECT id FROM projects WHERE organization_id = ?)
            $builder->whereIn(
                $table . '.project_id',
                Project::withoutGlobalScope(TenantScope::class)
                    ->where('organization_id', $organization->id)
                    ->select('id')
            );
        }
    }
}
