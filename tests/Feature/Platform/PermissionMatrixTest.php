<?php

namespace Tests\Feature\Platform;

use App\Models\StaffUser;
use Tests\TestCase;

class PermissionMatrixTest extends TestCase
{
    public function test_published_staff_matrix_matches_assignable_and_admin_permissions(): void
    {
        $guide = file_get_contents(base_path('docs/SECURITY_MAINTENANCE.md'));
        preg_match_all('/^\| `([a-z:]+)` \| (Assignable|No) \| Yes \|/m', $guide, $rows, PREG_SET_ORDER);
        $this->assertEqualsCanonicalizing(StaffUser::ADMIN_PERMISSIONS, array_column($rows, 1));
        $assignable = array_filter($rows, fn ($row) => $row[2] === 'Assignable');
        $this->assertEqualsCanonicalizing(StaffUser::DEFAULT_PERMISSIONS, array_column($assignable, 1));
    }
}
