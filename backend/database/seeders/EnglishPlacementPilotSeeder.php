<?php

namespace Database\\Seeders;

use App\\Models\\Center;
use App\\Models\\Language;
use App\\Models\\User;
use Illuminate\\Database\\Seeder;
use Illuminate\\Support\\Facades\\Artisan;
use RuntimeException;

class EnglishPlacementPilotSeeder extends Seeder
{
    /**
     * Import the reviewed-for-review English A1–A2 content tranche into the
     * demo center's Item Bank. The bundled pack is intentionally Draft-only:
     * this seeder never approves items, creates score bands, or publishes a test.
     */
    public function run(): void
    {
        $center = Center::query()
            ->where('slug', 'demo-center')
            ->first();

        if (! $center) {
            throw new RuntimeException(
                "The demo center was not found. Run UserRoleSeeder before EnglishPlacementPilotSeeder."
            );
        }

        $author = User::query()
            ->where('email', 'admin@example.com')
            ->first();

        if (! $author instanceof User
            || ! $author->isActive()
            || ! $author->hasRoleInCenter($center, 'center_admin')) {
            throw new RuntimeException(
                "An active center administrator (admin@example.com) is required to author demo Item Bank entries."
            );
        }

        $language = Language::query()->firstOrCreate(
            [
                'center_id' => $center->id,
                'code' => 'en',
            ],
            [
                'name' => 'English',
                'native_name' => 'English',
                'is_active' => true,
                'sort_order' => 1,
            ]
        );

        if (! $language->is_active) {
            throw new RuntimeException(
                "The English language must be active for the demo center before importing the Placement content pack."
            );
        }

        $exitCode = Artisan::call('placement:import-content-pack', [
            '--center' => $center->slug,
            '--actor' => $author->email,
            '--language' => $language->code,
            '--commit' => true,
        ]);

        $output = trim(Artisan::output());

        if ($exitCode !== 0) {
            throw new RuntimeException(
                "English Placement pilot content import failed.\n".$output
            );
        }

        $this->command?->info(
            $output !== ''
                ? $output
                : "English A1–A2 review items are present in the {$center->name} Item Bank as Draft revisions."
        );
    }
}
