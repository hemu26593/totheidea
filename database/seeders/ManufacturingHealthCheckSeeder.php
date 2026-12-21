<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Visitors\ManufacturingHealthCheck;
use App\Enums\HealthCheckDepartment;
use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * The Manufacturing Business Health Check 360° — the client's own instrument.
 *
 * REFERENCE CONTENT, NOT DEMONSTRATION DATA. It is the assessment every
 * visitor is actually given, so it is seeded from DatabaseSeeder alongside the
 * permission matrix and the first administrator, exactly as the participant
 * questionnaire is.
 *
 * IDEMPOTENT, and cheaply so: a published version is left exactly as it is.
 * That is not only to avoid duplicates — a published version is immutable
 * because assessments bind to it as the record of what was asked and how it
 * was scored, so rewriting one is not something this seeder is permitted to
 * do. Changing the instrument means authoring the next version.
 *
 * RUNNING IT TWICE IS SAFE, and so is running it against a database that
 * already holds assessments: it reads the published version, finds one, and
 * returns without writing. It creates no visitor, no customer and no
 * submission.
 *
 * NOTHING HERE READS THE SOURCE SPREADSHEET. The definition is transcribed
 * into ManufacturingHealthCheck; this seeder only publishes it. A deployment
 * needs no uploaded file.
 */
class ManufacturingHealthCheckSeeder extends Seeder
{
    public function run(): void
    {
        $healthCheck = app(ManufacturingHealthCheck::class);

        if ($healthCheck->isAvailable()) {
            $this->command?->info('Manufacturing Business Health Check 360° already published — skipping.');

            return;
        }

        $actor = $this->actor();

        if ($actor === null) {
            $this->command?->warn(
                'No user exists to attribute the health check to. Run `php artisan db:seed` '
                .'(which creates the Super Admin) and this seeder will publish it.'
            );

            return;
        }

        $version = $healthCheck->publish($actor);

        $this->command?->info(sprintf(
            'Manufacturing Business Health Check 360° published: version %d, %d departments, %d questions.',
            $version->version_number,
            count(HealthCheckDepartment::cases()),
            $version->questions()->count(),
        ));
    }

    /**
     * Who the publication is attributed to.
     *
     * A Super Admin where one exists, otherwise the first user. Publishing is
     * recorded against a real person because published_by is the evidence of
     * who put this instrument in front of the public — the same reason
     * FormVersion carries one.
     */
    private function actor(): ?User
    {
        // whereHas rather than Spatie's role() scope: role() throws
        // RoleDoesNotExist when the permission matrix has not been seeded, and
        // "no roles exist yet" is a situation this seeder must report calmly
        // rather than crash on.
        return User::query()
            ->whereHas('roles', fn ($query) => $query->where('name', UserRole::SuperAdmin->value))
            ->orderBy('id')
            ->first()
            ?? User::query()->orderBy('id')->first();
    }
}
