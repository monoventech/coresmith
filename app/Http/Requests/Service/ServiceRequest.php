<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Http\Requests\Service;

use App\Models\Server;
use App\Services\Deployment\EnvironmentFile;
use App\Services\SafeName;
use App\Services\Services\ServiceMemory;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

abstract class ServiceRequest extends FormRequest
{
    public const COMMAND_LENGTH = 4000;

    /**
     * @return array<string, mixed>
     */
    protected function settings(Server $server, bool $commandOptional, ?int $currentMemory = null): array
    {
        return [
            'command' => [Rule::requiredIf(!$commandOptional), 'nullable', 'string', 'max:' . self::COMMAND_LENGTH, 'not_regex:/\x00/'],
            'folder' => ['nullable', 'string', 'max:255', 'regex:' . SafeName::RELATIVE_PATH_PATTERN],
            'memory_mb' => ['required', 'integer', Rule::in(ServiceMemory::options($server, $currentMemory))],
            'variables' => ['nullable', 'string', 'max:65535', function (string $attribute, mixed $value, Closure $fail): void {
                $error = app(EnvironmentFile::class)->firstError((string) $value);

                if ($error !== null) {
                    $fail($error);
                }
            }],
            'local_network' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Give the service a name.',
            'name.max' => 'Keep the name to 60 characters.',
            'kind.required' => 'Pick what to run.',
            'kind.enum' => 'Pick what to run.',
            'command.required' => 'Enter the command to keep running.',
            'command.max' => 'Keep the command to ' . number_format(self::COMMAND_LENGTH) . ' characters, or put it in a script and run that.',
            'folder.regex' => "Use a folder inside the service's home, such as code or projects/bot.",
            'memory_mb.required' => 'Pick a memory limit.',
            'memory_mb.in' => 'Pick one of the memory limits listed. This server has no room for more.',
        ];
    }
}
