<?php

namespace Tests\Feature;

use App\Models\MentorProfile;
use App\Models\Subject;
use App\Models\SubjectCategory;
use App\Models\User;
use App\Support\SubjectCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubjectCatalogTest extends TestCase
{
    use RefreshDatabase;

    private function provider(string $email = 'p@example.com'): array
    {
        $u = User::create(['name' => 'P', 'email' => $email, 'password' => 'password', 'role' => 'mentor']);
        $u->forceFill(['provider_plan_active' => true, 'status' => 'active'])->save();
        $p = MentorProfile::create(['user_id' => $u->id, 'slug' => 'p-'.$u->id, 'profession' => 'Tutor', 'field' => 'Free text', 'verification_status' => 'approved', 'is_listed' => true]);

        return [$u, $p];
    }

    private function admin(): User
    {
        return User::create(['name' => 'A', 'email' => 'a@example.com', 'password' => 'password', 'role' => 'admin']);
    }

    public function test_catalog_has_the_ten_client_categories_and_is_idempotent(): void
    {
        $this->assertSame(10, SubjectCategory::count());
        $total = Subject::count();
        $this->assertSame(array_sum(array_map(fn ($c) => count($c[3]), SubjectCatalog::CATEGORIES)), $total);
        SubjectCatalog::seed();
        $this->assertSame($total, Subject::count());

        $r = $this->getJson('/api/v1/subjects?lang=ar')->assertOk();
        $this->assertCount(10, $r->json('data'));
        $this->assertSame('العلوم الإنسانية', $r->json('data.0.name'));
        $this->assertSame('التاريخ', $r->json('data.0.subjects.0.name'));
        $this->assertSame(0, Subject::whereNull('name_ar')->orWhereNull('name_he')->count()); // every seeded subject is translated
    }

    public function test_search_returns_only_matching_groups(): void
    {
        $r = $this->getJson('/api/v1/subjects?q=nursing')->assertOk();
        $this->assertCount(1, $r->json('data'));
        $this->assertSame('medicine-health', $r->json('data.0.slug'));
        $this->assertCount(1, $r->json('data.0.subjects'));
    }

    public function test_provider_selection_marketplace_filter_and_duplicates(): void
    {
        [$u, $p] = $this->provider();
        $math = Subject::where('name_en', 'Mathematics')->first();

        $this->actingAs($u)->putJson('/api/v1/mentor/subjects', ['subject_ids' => [$math->id]])->assertOk();
        $this->actingAs($u)->putJson('/api/v1/mentor/subjects', ['subject_ids' => [$math->id, $math->id]])->assertUnprocessable(); // duplicate ids refused
        $this->assertSame(1, $p->subjects()->count());
        $this->assertSame('Free text', $p->fresh()->field); // existing free-text field preserved

        $this->getJson('/api/v1/mentors?subject='.$math->slug)->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/api/v1/mentors?subject_category=exact-sciences')->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/api/v1/mentors?subject_category=humanities')->assertOk()->assertJsonPath('total', 0);
    }

    public function test_deactivated_subject_is_hidden_but_existing_selection_is_kept(): void
    {
        [$u, $p] = $this->provider();
        $admin = $this->admin();
        $s = Subject::where('name_en', 'Statistics')->first();
        $this->actingAs($u)->putJson('/api/v1/mentor/subjects', ['subject_ids' => [$s->id]])->assertOk();

        $this->actingAs($admin)->putJson("/api/v1/admin/subjects/{$s->id}", ['is_active' => false])->assertOk();
        $this->assertSame(1, $p->subjects()->count());
        $names = collect($this->getJson('/api/v1/subjects')->json('data'))->flatMap(fn ($c) => collect($c['subjects'])->pluck('names.en'));
        $this->assertFalse($names->contains('Statistics'));
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'subject.update', 'admin_id' => $admin->id]);
    }

    public function test_missing_subject_request_approve_and_reject_notify_the_provider(): void
    {
        [$u] = $this->provider();
        $admin = $this->admin();

        $this->actingAs($u)->postJson('/api/v1/mentor/subject-requests', ['name' => 'Mathematics'])->assertUnprocessable()->assertJsonPath('code', 'SUBJECT_EXISTS');
        $cat = SubjectCategory::where('slug', 'exact-sciences')->first();
        $id = $this->actingAs($u)->postJson('/api/v1/mentor/subject-requests', ['name' => 'Quantum Computing', 'subject_category_id' => $cat->id])->assertCreated()->json('data.id');
        // PROVIDER-SE-2: the administrator is notified the moment the request is filed.
        $this->assertDatabaseHas('notifications', ['user_id' => $admin->id, 'type' => 'subject.request_new']);
        $this->actingAs($u)->postJson('/api/v1/mentor/subject-requests', ['name' => 'quantum computing'])->assertUnprocessable()->assertJsonPath('code', 'SUBJECT_REQUEST_DUPLICATE');

        $this->actingAs($admin)->postJson("/api/v1/admin/subject-requests/{$id}/decide", ['decision' => 'approve'])->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertDatabaseHas('subjects', ['name_en' => 'Quantum Computing', 'subject_category_id' => $cat->id]);
        $this->assertDatabaseHas('notifications', ['user_id' => $u->id, 'type' => 'subject.request_approved']);
        $this->actingAs($admin)->postJson("/api/v1/admin/subject-requests/{$id}/decide", ['decision' => 'reject'])->assertStatus(409);

        $id2 = $this->actingAs($u)->postJson('/api/v1/mentor/subject-requests', ['name' => 'Basket Weaving'])->json('data.id');
        $this->actingAs($admin)->postJson("/api/v1/admin/subject-requests/{$id2}/decide", ['decision' => 'reject', 'decision_note' => 'Out of scope'])->assertOk();
        $this->assertDatabaseHas('notifications', ['user_id' => $u->id, 'type' => 'subject.request_rejected']);
        $this->assertDatabaseMissing('subjects', ['name_en' => 'Basket Weaving']);
    }

    public function test_only_admins_manage_and_only_providers_request(): void
    {
        $student = User::create(['name' => 'S', 'email' => 's@example.com', 'password' => 'password']);
        $this->actingAs($student)->getJson('/api/v1/admin/subject-requests')->assertForbidden();
        $this->actingAs($student)->postJson('/api/v1/mentor/subject-requests', ['name' => 'Anything'])->assertForbidden();
        $this->actingAs($student)->putJson('/api/v1/mentor/subjects', ['subject_ids' => []])->assertForbidden();
    }

    public function test_seeded_catalog_matches_the_client_supplied_list_exactly(): void
    {
        $blocks = preg_split('/\R\R+/', trim(file_get_contents(base_path('tests/fixtures/client-subjects-2026-12-03.txt'))));
        $expected = [];
        foreach ($blocks as $block) {
            [$cat, $list] = array_map('trim', explode('|', preg_replace('/\R/', '|', trim($block), 1), 2));
            $expected[$cat] = array_map('trim', explode(', ', preg_replace('/\R/', ' ', $list)));
        }
        $actual = SubjectCategory::with('subjects')->orderBy('sort_order')->get()->mapWithKeys(fn ($c) => [$c->name_en => $c->subjects->pluck('name_en')->all()])->all();

        $this->assertSame(array_keys($expected), array_keys($actual), 'categories (names and order)');
        foreach ($expected as $cat => $subjects) {
            $this->assertSame([], array_values(array_diff($subjects, $actual[$cat])), "missing in {$cat}");
            $this->assertSame([], array_values(array_diff($actual[$cat], $subjects)), "extra in {$cat}");
            $this->assertCount(count($subjects), $actual[$cat], "duplicates in {$cat}");
        }
    }
}
