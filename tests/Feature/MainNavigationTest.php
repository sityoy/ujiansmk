<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AcademicYear;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MainNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_roles_visible_navigation_opens_as_a_signed_in_user(): void
    {
        $this->withoutVite();
        $this->get(route('login'))->assertOk();
        $year = AcademicYear::create([
            'name' => '2026/2027', 'starts_on' => '2026-07-01', 'ends_on' => '2027-06-30', 'is_active' => true,
        ]);
        $class = SchoolClass::create(['academic_year_id' => $year->id, 'name' => 'X-1', 'grade_level' => 10]);

        foreach (UserRole::cases() as $role) {
            $user = User::factory()->create(['role' => $role, 'is_active' => true, 'must_change_password' => false]);
            if ($role === UserRole::Student) {
                Student::create([
                    'user_id' => $user->id, 'school_class_id' => $class->id, 'student_number' => '101',
                    'full_name' => 'Peserta Pemeriksaan Menu', 'is_active' => true,
                ]);
            }

            $dashboard = $this->actingAs($user)->followingRedirects()->get(route('dashboard'))->assertOk();
            $document = new DOMDocument;
            $document->loadHTML($dashboard->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $menu = (new DOMXPath($document))->query('//*[@data-sidebar-nav]//a[@href]');
            $this->assertGreaterThan(1, $menu->length, $role->value.' should render a navigation menu.');
            $links = [];
            foreach ($menu as $link) {
                $links[] = $link->getAttribute('href');
            }

            foreach (array_unique($links) as $url) {
                $this->assertSame(200, $this->followingRedirects()->get($url)->status(), $role->value.' could not open '.$url);
            }
        }
    }
}
