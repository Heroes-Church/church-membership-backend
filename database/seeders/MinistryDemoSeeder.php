<?php

namespace Database\Seeders;

use App\Models\Ministry;
use App\Models\Church;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class MinistryDemoSeeder extends Seeder
{
    /**
     * Seed Heroes Church ministry demonstration records.
     */
    public function run(): void
    {
        // Prevent accidental execution in production.
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException(
                'MinistryDemoSeeder may only run in local or testing environments.'
            );
        }

        $slug = config('church.default_slug');
        $targets = is_string($slug) && $slug !== ''
            ? Church::query()->where('slug', $slug)->where('is_active', true)->limit(2)->pluck('id')
            : collect();
        if ($targets->count() !== 1) {
            throw new RuntimeException('Configure church.default_slug to identify exactly one active demo church.');
        }
        $churchId = $targets->sole();

        $ministries = [

            // ---------------------------------------------
            // Ministries explicitly documented in the
            // client requirements and research manuscript.
            // ---------------------------------------------

            [
                'name' => 'Engage',
                'description' => 'Supports visitor engagement, welcoming, Sunday service attendance monitoring, and church announcements.',
            ],

            [
                'name' => 'Membership',
                'description' => 'Manages church membership records, membership progression, onboarding, and authorized member information updates.',
            ],

            [
                'name' => 'Serves',
                'description' => 'Supports ministry participation, volunteer coordination, church announcements, and other approved service-related responsibilities.',
            ],

            [
                'name' => 'Gathers',
                'description' => 'Supports the coordination of church gatherings, events, and event-related announcements.',
            ],

            [
                'name' => 'HOST',
                'description' => 'Manages church supplies, equipment, and related inventory records.',
            ],

            // ---------------------------------------------
            // Additional ministry and team references.
            // Official responsibilities and organizational
            // classifications are subject to confirmation.
            // ---------------------------------------------

            [
                'name' => 'Create',
                'description' => 'Ministry referenced during the church consultation. Official responsibilities are subject to confirmation.',
            ],

            [
                'name' => 'Tech',
                'description' => 'Technical ministry referenced in the planning and consultation documents. Specific responsibilities are subject to confirmation.',
            ],

            [
                'name' => 'Little Heroes',
                'description' => 'Supports children-related church activities and attendance monitoring.',
            ],

            [
                'name' => 'Youth Ministry',
                'description' => 'Supports youth participation and engagement in church activities. Official ministry name is subject to confirmation.',
            ],

            [
                'name' => 'Heroes Social',
                'description' => 'Supports church communication and announcements through social media platforms.',
            ],
        ];

        $created = 0;
        $existing = 0;

        DB::transaction(function () use (
            $ministries,
            $churchId,
            &$created,
            &$existing
        ) {
            foreach ($ministries as $ministry) {
                $record = Ministry::firstOrCreate(
                    [
                        'church_id' => $churchId,
                        'name' => $ministry['name'],
                    ],
                    [
                        'description' => $ministry['description'],
                        'is_active' => true,
                    ]
                );

                if ($record->wasRecentlyCreated) {
                    $created++;

                    $this->command?->info(
                        "Created ministry: {$record->name}"
                    );
                } else {
                    $existing++;

                    $this->command?->line(
                        "Ministry already exists: {$record->name}"
                    );
                }
            }
        });

        $this->command?->newLine();
        $this->command?->info('Ministry demo seeding completed.');
        $this->command?->info("Church ID: {$churchId}");
        $this->command?->info("New ministries: {$created}");
        $this->command?->info("Existing ministries skipped: {$existing}");
    }
}
