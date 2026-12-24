<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;

class StoreContainerSnapshotRequest extends FormRequest
{
    public function rules(): array
    {
        $string = ['required', 'string', 'max:255'];
        $nullableString = ['nullable', 'string', 'max:255'];
        $dockerName = 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]*$/D';
        $integer = ['required', 'integer', 'min:0', 'max:2147483647'];
        $date = ['nullable', 'string', 'max:255', 'date'];
        $now = now();

        return [
            'captured_at' => [
                'required', 'string', 'max:255', 'date',
                'after_or_equal:'.$now->copy()->subDay()->toIso8601String(),
                'before_or_equal:'.$now->copy()->addMinutes(5)->toIso8601String(),
            ],
            'agent_version' => $string,
            'host' => ['required', 'array'],
            'host.mem_total_mb' => $integer,
            'host.nproc' => $integer,
            'containers' => ['present', 'array', 'list', 'max:1000'],
            'containers.*' => ['required', 'array', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_array($value)) {
                    return;
                }
                $swarm = $value['swarm_service'] ?? null;
                $project = $value['compose_project'] ?? null;
                $service = $value['compose_service'] ?? null;
                $name = $value['name'] ?? null;
                if (is_string($swarm) && $swarm !== '') {
                    $key = 'swarm:'.$swarm;
                } elseif (is_string($project) && $project !== '' && is_string($service) && $service !== '') {
                    $key = 'compose:'.$project.'/'.$service;
                } elseif (is_string($name)) {
                    $key = 'container:'.$name;
                } else {
                    return;
                }
                if (mb_strlen($key) > 255) {
                    $fail('The logical service key must not exceed 255 characters.');
                }
            }],
            'containers.*.id' => $string,
            'containers.*.name' => [...$string, $dockerName],
            'containers.*.image' => $nullableString,
            'containers.*.state' => ['required', 'string', 'in:running,exited,restarting,paused,dead,created,removing'],
            'containers.*.health' => ['nullable', 'string', 'in:healthy,unhealthy,starting,none'],
            'containers.*.exit_code' => ['nullable', 'integer', 'between:0,32767'],
            'containers.*.oom_killed' => ['required', 'boolean'],
            'containers.*.restart_count' => $integer,
            'containers.*.started_at' => $date,
            'containers.*.finished_at' => $date,
            'containers.*.swarm_service' => [...$nullableString, $dockerName],
            'containers.*.swarm_task_id' => $nullableString,
            'containers.*.compose_project' => [...$nullableString, $dockerName],
            'containers.*.compose_service' => [...$nullableString, $dockerName],
            'containers.*.cpu_percent' => ['required', 'numeric', 'between:0,99999.99'],
            'containers.*.mem_used_mb' => $integer,
            'containers.*.mem_limit_mb' => ['nullable', 'integer', 'between:0,2147483647'],
            'containers.*.image_size_mb' => ['nullable', 'integer', 'between:0,2147483647'],
            'services' => ['present', 'array', 'list', 'max:500'],
            'services.*' => ['required', 'array'],
            'services.*.name' => ['required', 'string', 'max:249', 'distinct', $dockerName],
            'services.*.mode' => $string,
            'services.*.replicas_running' => ['required', 'integer', 'between:0,32767'],
            'services.*.replicas_desired' => ['required', 'integer', 'between:0,32767'],
            'services.*.update_state' => ['nullable', 'string', 'max:32'],
            'services.*.updated_at' => $date,
            'tasks' => ['present', 'array', 'list', 'max:5000'],
            'tasks.*' => ['required', 'array'],
            'tasks.*.id' => $string,
            'tasks.*.service' => [...$string, $dockerName],
            'tasks.*.desired_state' => $string,
            'tasks.*.state' => $string,
            'tasks.*.error' => $nullableString,
            'tasks.*.timestamp' => $date,
        ];
    }
}
