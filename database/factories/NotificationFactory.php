<?php

namespace Database\Factories;

use App\Models\AlertRule;
use App\Models\Notification;
use App\Models\Project;
use App\Models\Subscriber;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Notification>
 */
class NotificationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id'    => Project::factory(),
            'subscriber_id' => Subscriber::factory(),
            'alert_rule_id' => AlertRule::factory(),
            'payload'       => ['event' => fake()->word(), 'value' => fake()->numberBetween(1, 100)],
            'status'        => 'pending',
        ];
    }

    /**
     * Associate the notification with a specific project.
     */
    public function forProject(Project $project): static
    {
        return $this->state(fn (array $attributes) => [
            'project_id' => $project->id,
        ]);
    }

    /**
     * Associate the notification with a specific subscriber.
     */
    public function forSubscriber(Subscriber $subscriber): static
    {
        return $this->state(fn (array $attributes) => [
            'subscriber_id' => $subscriber->id,
        ]);
    }

    /**
     * Associate the notification with a specific alert rule.
     */
    public function forAlertRule(AlertRule $alertRule): static
    {
        return $this->state(fn (array $attributes) => [
            'alert_rule_id' => $alertRule->id,
        ]);
    }
}
