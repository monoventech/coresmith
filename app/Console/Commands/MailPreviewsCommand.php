<?php

// Copyright 2026 Monoven Ltd. All rights reserved.
// Licensed under the Elastic License v2 (ELv2).
// See LICENSE file in the project root.

declare(strict_types=1);

namespace App\Console\Commands;

use Database\Seeders\Support\MailPreviews;
use Illuminate\Console\Command;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

final class MailPreviewsCommand extends Command
{
    protected $signature = 'coresmith:mail-previews {--path= : The folder to write the previews into}';

    protected $description = 'Write every email Coresmith sends, with example data, as HTML and text files';

    public function handle(Markdown $markdown): int
    {
        if ($this->laravel->isProduction()) {
            $this->error('Email previews make example records, so they only run outside production.');

            return self::FAILURE;
        }

        $path = (string) ($this->option('path') ?: storage_path('app/mail-previews'));
        File::ensureDirectoryExists($path);

        $written = [];

        DB::beginTransaction();

        try {
            foreach (MailPreviews::all() as $name => [$notification, $notifiable]) {
                $message = $notification->toMail($notifiable);

                if (!$message instanceof MailMessage) {
                    continue;
                }

                File::put("{$path}/{$name}.html", (string) $message->render());
                File::put("{$path}/{$name}.txt", (string) $markdown->renderText($message->markdown, $message->data()));
                $written[$name] = (string) $message->subject;
            }
        } finally {
            DB::rollBack();
        }

        File::put("{$path}/previews.json", (string) json_encode($written, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $this->info('Wrote ' . count($written) . " emails to {$path}.");

        return self::SUCCESS;
    }
}
