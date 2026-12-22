<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * What a real deployment needs before anybody signs in: the permission matrix,
 * the first administrator, and the client's own two instruments.
 *
 * Both instruments are reference content rather than demonstration data - the
 * questionnaire is what every participant is given, and the health check is
 * what every visitor is given - so they are seeded here and not only by the
 * demo pipeline. They run last because publishing one is attributed to the
 * Super Admin created above, and both are idempotent, so running `db:seed`
 * again publishes nothing twice.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            RolePermissionSeeder::class,
            SuperAdminSeeder::class,
            ParticipantQuestionnaireSeeder::class,
            ManufacturingHealthCheckSeeder::class,
        ]);
    }
}
