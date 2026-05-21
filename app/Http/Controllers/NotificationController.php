<?php

namespace App\Http\Controllers;

use App\Http\Resources\NotificationResource;
use App\Models\Notification;
use App\Models\Project;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class NotificationController extends Controller
{
    /**
     * Display a paginated listing of notifications scoped to the specified Project.
     *
     * Supports eager-loading subscriber and alert_rule via ?includes=subscriber,alert_rule
     */
    public function index(Request $request, Project $project): AnonymousResourceCollection
    {
        $query = $project->notifications();

        if ($request->has('includes')) {
            $includes = array_map('trim', explode(',', $request->query('includes')));

            $relations = [];

            if (in_array('subscriber', $includes, true)) {
                $relations[] = 'subscriber';
            }

            if (in_array('alert_rule', $includes, true)) {
                $relations[] = 'alertRule';
            }

            if (!empty($relations)) {
                $query->with($relations);
            }
        }

        return NotificationResource::collection($query->paginate(15));
    }

    /**
     * Display the specified notification.
     *
     * TenantScope ensures the notification belongs to the resolved Organization.
     */
    public function show(Project $project, Notification $notification): NotificationResource
    {
        return new NotificationResource($notification);
    }
}
