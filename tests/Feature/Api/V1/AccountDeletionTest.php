<?php

namespace Tests\Feature\Api\V1;

use App\Models\Sermon;
use App\Models\SermonCompanion;
use App\Models\User;
use App\Models\YoutubeConnection;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AccountDeletionTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_incorrect_supplied_password_is_rejected_before_deletion(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->deleteJson('/api/v1/user', ['confirmation' => 'DELETE', 'current_password' => 'wrong'])
            ->assertUnprocessable()->assertInvalid(['current_password']);

        $this->assertModelExists($user);
    }

    public function test_deletion_removes_account_files_and_revokes_google_access(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://oauth2.googleapis.com/revoke' => Http::response('', 200)]);
        Storage::fake('local');
        $user = User::factory()->create();
        YoutubeConnection::factory()->for($user)->create(['refresh_token' => 'test-refresh-token']);
        Sermon::factory()->for($user)->create();
        SermonCompanion::factory()->for($user)->create();
        Storage::disk('local')->put("sermons/{$user->id}/media/recording.mp3", 'audio');
        Storage::disk('local')->put("sermon-companions/{$user->id}/1/note.jpg", 'image');

        $this->actingAs($user)->deleteJson('/api/v1/user', ['confirmation' => 'DELETE', 'current_password' => 'password'])
            ->assertOk()->assertJsonPath('message', 'Account permanently deleted.');

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertDatabaseMissing('youtube_connections', ['user_id' => $user->id]);
        $this->assertDatabaseMissing('sermons', ['user_id' => $user->id]);
        Storage::disk('local')->assertMissing("sermons/{$user->id}/media/recording.mp3");
        Storage::disk('local')->assertMissing("sermon-companions/{$user->id}/1/note.jpg");
        Http::assertSent(fn ($request): bool => $request->url() === 'https://oauth2.googleapis.com/revoke'
            && $request['token'] === 'test-refresh-token');
    }

    public function test_failed_google_revocation_preserves_account_and_files(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://oauth2.googleapis.com/revoke' => Http::response(['error' => 'server_error'], 503)]);
        Storage::fake('local');
        $user = User::factory()->create();
        YoutubeConnection::factory()->for($user)->create();
        Storage::disk('local')->put("sermons/{$user->id}/media/recording.mp3", 'audio');

        $this->actingAs($user)->deleteJson('/api/v1/user', ['confirmation' => 'DELETE', 'current_password' => 'password'])
            ->assertServerError();

        $this->assertModelExists($user);
        Storage::disk('local')->assertExists("sermons/{$user->id}/media/recording.mp3");
    }
}
