<?php

namespace Tests\Feature;

use App\Events\MessageSent;
use App\Events\NewMessageNotification;
use App\Events\OwnershipTransferAccepted;
use App\Events\OwnershipTransferCancelled;
use App\Events\OwnershipTransferDeclined;
use App\Events\OwnershipTransferOffered;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class MessagingGroupsPrivacyTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_search_matches_name_and_email_without_private_fields_and_requires_authentication(): void
    {
        $self = User::factory()->create(['name' => 'Persona Autenticada']);
        $nameMatch = User::factory()->create(['name' => 'Ana Confidencial', 'email' => 'name@example.test', 'phone' => '111']);
        User::factory()->create(['name' => 'Otra Persona', 'email' => 'ana-search@example.test', 'phone' => '222']);

        $this->getJson('/api/users/search?query=Ana')->assertUnauthorized();
        $response = $this->actingAs($self)->getJson('/api/users/search?query=example.test')->assertOk();
        $response->assertJsonMissingPath('0.email')->assertJsonMissingPath('0.phone');
        $this->assertCount(2, $response->json());
        $this->assertSame(['id', 'name', 'avatar_url', 'is_online'], array_keys($response->json()[0]));
        $this->assertNotContains($self->id, array_column($response->json(), 'id'));
        foreach (range(1, 12) as $index) User::factory()->create(['email' => 'limit-search-'.$index.'@example.test']);
        $this->getJson('/api/users/search?query=limit-search')->assertOk()->assertJsonCount(10);
        $this->actingAs($self)->getJson('/api/users/search')->assertUnprocessable();
        $this->assertNotNull($nameMatch->id);
    }

    public function test_direct_conversation_is_reused_instead_of_duplicated(): void
    {
        $creator = User::factory()->create();
        $member = User::factory()->create();
        $this->actingAs($creator)->postJson('/api/conversations', ['user_ids' => [$member->id]])->assertCreated();
        $this->postJson('/api/conversations', ['user_ids' => [$creator->id, $member->id]])->assertOk();
        $this->assertDatabaseCount('conversations', 1);
    }

    public function test_direct_conversation_creation_accepts_empty_or_missing_name(): void
    {
        $creator = User::factory()->create();
        $member = User::factory()->create();

        // El cliente web envía name vacío en chats directos; no debe responder 422.
        $this->actingAs($creator)->postJson('/api/conversations', [
            'user_ids' => [$member->id], 'name' => '', 'is_group' => false,
        ])->assertCreated()->assertJsonPath('is_group', false);

        $other = User::factory()->create();
        $this->postJson('/api/conversations', ['user_ids' => [$other->id], 'is_group' => false])
            ->assertCreated()->assertJsonPath('is_group', false);

        // Un grupo sí exige nombre.
        $this->postJson('/api/conversations', [
            'user_ids' => [$member->id], 'name' => '', 'is_group' => true,
        ])->assertUnprocessable();
    }

    public function test_group_creation_deduplicates_creator_and_requires_another_member(): void
    {
        $creator = User::factory()->create();
        $member = User::factory()->create();
        $this->actingAs($creator)->postJson('/api/conversations', [
            'is_group' => true, 'name' => 'Equipo', 'user_ids' => [$creator->id, $member->id, $member->id],
        ])->assertCreated()->assertJsonCount(2, 'participants')->assertJsonMissingPath('participants.0.email');
        $this->assertDatabaseHas('conversation_participants', ['user_id' => $creator->id, 'role' => 'creator']);
        $this->assertDatabaseHas('conversation_participants', ['user_id' => $member->id, 'role' => 'member']);
        $this->actingAs($creator)->postJson('/api/conversations', [
            'is_group' => true, 'name' => 'Vacío', 'user_ids' => [$creator->id],
        ])->assertUnprocessable();
    }

    public function test_group_member_limit_is_100_and_overflow_is_atomic(): void
    {
        $creator = User::factory()->create();
        $group = Conversation::create(['name' => 'Límite', 'is_group' => true, 'created_by' => $creator->id]);
        $group->participants()->attach($creator->id, ['role' => 'creator']);
        $ids = User::factory()->count(100)->create()->modelKeys();
        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/participants', ['user_ids' => array_slice($ids, 0, 99)])
            ->assertOk()->assertJsonCount(100, 'participants');
        $this->postJson('/api/conversations/'.$group->id.'/participants', ['user_ids' => $ids])->assertUnprocessable();
        $this->assertSame(100, $group->participants()->count());
    }

    public function test_group_membership_and_creator_only_actions_are_enforced(): void
    {
        [$group, $creator, $admin, $member, $outsider] = $this->makeGroup();
        $group->participants()->updateExistingPivot($admin->id, ['role' => 'admin']);
        $this->getJson('/api/conversations/'.$group->id)->assertUnauthorized();
        $this->actingAs($creator)->getJson('/api/conversations/99999999')->assertNotFound();
        $this->actingAs($outsider)->getJson('/api/conversations/'.$group->id)->assertForbidden();
        $this->actingAs($admin)->patchJson('/api/conversations/'.$group->id.'/participants/'.$member->id.'/role', ['role' => 'admin'])->assertForbidden();
        $this->actingAs($admin)->deleteJson('/api/conversations/'.$group->id.'/participants/'.$creator->id)->assertForbidden();
        $this->actingAs($creator)->patchJson('/api/conversations/'.$group->id.'/participants/'.$member->id.'/role', ['role' => 'admin'])->assertOk();
    }

    public function test_admin_cannot_remove_another_admin_and_pending_offer_remains_unchanged(): void
    {
        Event::fake();
        [$group, $creator, $admin, $recipient] = $this->makeGroup();
        $group->participants()->updateExistingPivot($admin->id, ['role' => 'admin']);
        $group->participants()->updateExistingPivot($recipient->id, ['role' => 'admin']);

        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/transfer-ownership', [
            'user_id' => $recipient->id,
        ])->assertStatus(202);

        $this->actingAs($admin)->deleteJson('/api/conversations/'.$group->id.'/participants/'.$recipient->id)->assertForbidden();

        $this->assertSame('pending', $group->ownershipTransfers()->latest('id')->firstOrFail()->status);
        $this->assertSame($creator->id, $group->fresh()->created_by);
        $this->assertSame('creator', $group->fresh()->roleFor($creator->id));
        $this->assertSame('admin', $group->fresh()->roleFor($admin->id));
        $this->assertSame('admin', $group->fresh()->roleFor($recipient->id));
        $this->assertTrue($group->fresh()->isMember($recipient->id));
        Event::assertNotDispatched(OwnershipTransferCancelled::class);
    }

    public function test_admin_can_remove_pending_transfer_recipient_member_and_offer_is_cancelled(): void
    {
        Event::fake();
        [$group, $creator, $admin, $recipient] = $this->makeGroup();
        $group->participants()->updateExistingPivot($admin->id, ['role' => 'admin']);

        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/transfer-ownership', [
            'user_id' => $recipient->id,
        ])->assertStatus(202);

        $this->actingAs($admin)->deleteJson('/api/conversations/'.$group->id.'/participants/'.$recipient->id)->assertOk();

        $offer = $group->ownershipTransfers()->latest('id')->firstOrFail();
        $this->assertSame('cancelled', $offer->status);
        $this->assertSame($creator->id, $group->fresh()->created_by);
        $this->assertSame('creator', $group->fresh()->roleFor($creator->id));
        $this->assertSame('admin', $group->fresh()->roleFor($admin->id));
        $this->assertFalse($group->fresh()->isMember($recipient->id));

        Event::assertDispatched(OwnershipTransferCancelled::class, function (OwnershipTransferCancelled $event) use ($group, $creator, $recipient) {
            return $event->broadcastWith() === [
                'conversation_id' => $group->id,
                'requested_by_id' => $creator->id,
                'target_id' => $recipient->id,
            ] && collect($event->broadcastOn())->pluck('name')->all() === [
                'private-user.'.$creator->id,
                'private-user.'.$recipient->id,
            ];
        });
    }

    public function test_role_change_validation_rejects_roles_outside_admin_or_member(): void
    {
        [$group, $creator, , $member] = $this->makeGroup();

        $this->actingAs($creator)->patchJson('/api/conversations/'.$group->id.'/participants/'.$member->id.'/role', [
            'role' => 'creator',
        ])->assertUnprocessable();

        $this->assertSame('member', $group->fresh()->roleFor($member->id));
        $this->assertSame('creator', $group->fresh()->roleFor($creator->id));
    }

    public function test_transfer_offer_does_not_change_owner_until_recipient_accepts(): void
    {
        [$group, $creator, $admin] = $this->makeGroup();
        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/transfer-ownership', ['user_id' => $admin->id])
            ->assertStatus(202)->assertJsonStructure(['message']);
        $this->assertSame($creator->id, $group->fresh()->created_by);
        $this->assertSame('creator', $group->fresh()->roleFor($creator->id));
        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/transfer-ownership/accept')->assertForbidden();
        $this->actingAs($admin)->postJson('/api/conversations/'.$group->id.'/transfer-ownership/accept')->assertOk();
        $this->actingAs($admin)->postJson('/api/conversations/'.$group->id.'/transfer-ownership/accept')->assertUnprocessable();
        $this->assertSame($admin->id, $group->fresh()->created_by);
        $this->assertSame('admin', $group->fresh()->roleFor($creator->id));
    }

    public function test_transfer_events_are_private_and_expose_pending_only_to_both_parties(): void
    {
        Event::fake([OwnershipTransferOffered::class, OwnershipTransferCancelled::class, OwnershipTransferDeclined::class, OwnershipTransferAccepted::class]);
        [$group, $creator, $admin, $member] = $this->makeGroup();

        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/transfer-ownership', ['user_id' => $admin->id])
            ->assertStatus(202);

        Event::assertDispatched(OwnershipTransferOffered::class, function (OwnershipTransferOffered $event) use ($group, $creator, $admin) {
            return $event->broadcastOn()->name === 'private-user.'.$admin->id
                && $event->broadcastAs() === 'ownership.transfer.offered'
                && $event->broadcastWith() === [
                    'conversation_id' => $group->id,
                    'group_name' => 'Pruebas',
                    'requested_by' => ['id' => $creator->id, 'name' => $creator->name, 'avatar_url' => null],
                ];
        });

        $this->actingAs($creator)->getJson('/api/conversations/'.$group->id)->assertOk()->assertJsonPath('pending_transfer.target_id', $admin->id);
        $this->actingAs($admin)->getJson('/api/conversations/'.$group->id)->assertOk()->assertJsonPath('pending_transfer.requested_by_id', $creator->id);
        $this->actingAs($member)->getJson('/api/conversations/'.$group->id)->assertOk()->assertJsonMissingPath('pending_transfer');

        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/transfer-ownership/cancel')->assertOk();
        Event::assertDispatched(OwnershipTransferCancelled::class, function (OwnershipTransferCancelled $event) use ($group, $creator, $admin) {
            return $event->broadcastWith() === ['conversation_id' => $group->id, 'requested_by_id' => $creator->id, 'target_id' => $admin->id]
                && collect($event->broadcastOn())->pluck('name')->all() === ['private-user.'.$creator->id, 'private-user.'.$admin->id];
        });
        $this->assertSame($creator->id, $group->fresh()->created_by);
        $this->assertSame('creator', $group->fresh()->roleFor($creator->id));
        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/transfer-ownership/cancel')->assertUnprocessable();

        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/transfer-ownership', ['user_id' => $admin->id])->assertStatus(202);
        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/transfer-ownership/decline')->assertForbidden();
        $this->actingAs($admin)->postJson('/api/conversations/'.$group->id.'/transfer-ownership/decline')->assertOk();
        Event::assertDispatched(OwnershipTransferDeclined::class, fn (OwnershipTransferDeclined $event) => $event->broadcastWith() === [
            'conversation_id' => $group->id, 'requested_by_id' => $creator->id, 'target_id' => $admin->id,
        ]);
        $this->assertSame($creator->id, $group->fresh()->created_by);

        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/transfer-ownership', ['user_id' => $admin->id])->assertStatus(202);
        $this->actingAs($admin)->postJson('/api/conversations/'.$group->id.'/transfer-ownership/accept')->assertOk();
        Event::assertDispatched(OwnershipTransferAccepted::class, fn (OwnershipTransferAccepted $event) =>
            $event->broadcastOn()->name === 'private-conversation.'.$group->id
            && $event->broadcastWith() === ['conversation_id' => $group->id, 'previous_creator_id' => $creator->id, 'created_by' => $admin->id]
        );
    }

    public function test_group_profile_responses_keep_pending_transfer_private_to_offer_parties(): void
    {
        Event::fake([OwnershipTransferOffered::class]);
        [$group, $creator, $recipient, $otherMember, $outsider] = $this->makeGroup();
        $group->participants()->updateExistingPivot($recipient->id, ['role' => 'admin']);
        $group->participants()->updateExistingPivot($otherMember->id, ['role' => 'admin']);

        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/transfer-ownership', [
            'user_id' => $recipient->id,
        ])->assertStatus(202);

        $this->actingAs($creator)->patchJson('/api/conversations/'.$group->id, ['name' => 'Creador'])->assertOk()
            ->assertJsonPath('pending_transfer.target_id', $recipient->id);
        $this->postJson('/api/conversations/'.$group->id.'/participants', ['user_ids' => [$outsider->id]])->assertOk()
            ->assertJsonPath('pending_transfer.requested_by_id', $creator->id);
        $this->patchJson('/api/conversations/'.$group->id.'/participants/'.$otherMember->id.'/role', ['role' => 'member'])->assertOk()
            ->assertJsonPath('pending_transfer.target_id', $recipient->id);
        $this->patchJson('/api/conversations/'.$group->id.'/participants/'.$outsider->id.'/role', ['role' => 'admin'])->assertOk()
            ->assertJsonPath('pending_transfer.target_id', $recipient->id);
        $this->actingAs($recipient)->patchJson('/api/conversations/'.$group->id, ['name' => 'Destinatario'])->assertOk()
            ->assertJsonPath('pending_transfer.target_id', $recipient->id);

        $this->actingAs($outsider)->patchJson('/api/conversations/'.$group->id, ['name' => 'Tercero'])->assertOk()
            ->assertJsonMissingPath('pending_transfer');
        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/archive')->assertOk()
            ->assertJsonPath('group.pending_transfer.target_id', $recipient->id);
    }

    public function test_message_events_serialize_avatar_url_without_raw_storage_key(): void
    {
        Storage::fake('local');
        $sender = User::factory()->create();
        $recipient = User::factory()->create();
        $conversation = Conversation::create(['is_group' => false, 'created_by' => $sender->id]);
        $conversation->participants()->attach([$sender->id, $recipient->id]);
        $key = 'profile-avatars/'.Str::uuid().'.png';
        Storage::disk('local')->put($key, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/rQAAAABJRU5ErkJggg=='));
        $sender->update(['avatar' => $key]);
        $message = Message::create(['conversation_id' => $conversation->id, 'user_id' => $sender->id, 'content' => 'Hola', 'type' => 'text']);

        $sent = (new MessageSent($message->load('user', 'attachment')))->broadcastWith();
        $notification = (new NewMessageNotification($message->load('user'), $recipient->id))->broadcastWith();
        foreach ([$sent, $notification] as $payload) {
            $this->assertSame('/api/users/'.$sender->id.'/avatar', $payload['message']['user']['avatar_url']);
            $this->assertStringNotContainsString('profile-avatars', json_encode($payload));
        }
    }

    public function test_private_avatar_endpoints_require_visibility_membership_and_safe_headers(): void
    {
        Storage::fake('local');
        [$group, $creator, , $member, $outsider] = $this->makeGroup();
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/rQAAAABJRU5ErkJggg==');
        $userKey = 'profile-avatars/'.Str::uuid().'.png';
        $groupKey = 'group-avatars/'.Str::uuid().'.png';
        Storage::disk('local')->put($userKey, $png);
        Storage::disk('local')->put($groupKey, $png);
        $creator->update(['avatar' => $userKey]);
        $group->update(['avatar' => $groupKey]);

        $this->actingAs($member)->get('/api/users/'.$creator->id.'/avatar')
            ->assertOk()->assertHeader('content-type', 'image/png')
            ->assertHeader('cache-control', 'no-store, private')
            ->assertHeader('x-content-type-options', 'nosniff');
        $this->actingAs($member)->get('/api/conversations/'.$group->id.'/avatar')
            ->assertOk()
            ->assertHeader('content-type', 'image/png')
            ->assertHeader('cache-control', 'no-store, private')
            ->assertHeader('x-content-type-options', 'nosniff')
            ->assertHeader('content-disposition', 'inline; filename="avatar.png"')
            ->assertStreamedContent($png);
        $this->actingAs($outsider)->get('/api/conversations/'.$group->id.'/avatar')->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/users/'.$creator->id.'/avatar')->assertUnauthorized();
        $this->getJson('/api/conversations/'.$group->id.'/avatar')->assertUnauthorized();
    }

    public function test_user_search_only_returns_avatar_url_for_shared_conversations_and_avatar_get_matches_visibility(): void
    {
        Storage::fake('local');
        $viewer = User::factory()->create(['name' => 'Avatar Search Viewer']);
        $shared = User::factory()->create(['name' => 'Avatar Search Shared']);
        $outsider = User::factory()->create(['name' => 'Avatar Search Outsider']);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/rQAAAABJRU5ErkJggg==');

        foreach ([$viewer, $shared, $outsider] as $user) {
            $key = 'profile-avatars/'.Str::uuid().'.png';
            Storage::disk('local')->put($key, $png);
            $user->update(['avatar' => $key]);
        }

        $conversation = Conversation::create(['is_group' => false, 'created_by' => $viewer->id]);
        $conversation->participants()->attach([$viewer->id, $shared->id]);

        $results = $this->actingAs($viewer)->getJson('/api/users/search?query=Avatar%20Search')
            ->assertOk()
            ->assertJsonCount(2)
            ->json();
        $byId = collect($results)->keyBy('id');

        $this->assertSame('/api/users/'.$shared->id.'/avatar', $byId[$shared->id]['avatar_url']);
        $this->assertSame(['id', 'name', 'avatar_url', 'is_online'], array_keys($byId[$shared->id]));
        $this->assertNull($byId[$outsider->id]['avatar_url']);
        $this->assertSame($outsider->name, $byId[$outsider->id]['name']);
        $this->assertIsBool($byId[$outsider->id]['is_online']);

        $this->get('/api/users/'.$shared->id.'/avatar')
            ->assertOk()
            ->assertHeader('content-type', 'image/png')
            ->assertHeader('cache-control', 'no-store, private')
            ->assertHeader('x-content-type-options', 'nosniff')
            ->assertHeader('content-disposition', 'inline; filename="avatar.png"')
            ->assertStreamedContent($png);
        $this->get('/api/users/'.$viewer->id.'/avatar')->assertOk()->assertHeader('content-type', 'image/png');

        $invisible = $this->getJson('/api/users/'.$outsider->id.'/avatar');
        $missing = $this->getJson('/api/users/99999999/avatar');
        $withoutPhoto = User::factory()->create();
        $conversation->participants()->attach($withoutPhoto->id);
        $noPhoto = $this->getJson('/api/users/'.$withoutPhoto->id.'/avatar');

        foreach ([$invisible, $missing, $noPhoto] as $response) {
            $response->assertNotFound()->assertExactJson(['message' => 'Avatar no encontrado.']);
        }
        $this->assertSame($invisible->status(), $missing->status());
        $this->assertSame($invisible->json(), $missing->json());
        $this->assertSame($invisible->json(), $noPhoto->json());
    }

    public function test_leaving_group_as_pending_transfer_recipient_cancels_offer_atomically_and_allows_new_offer(): void
    {
        Event::fake();
        [$group, $creator, $recipient, $otherMember] = $this->makeGroup();
        $group->participants()->updateExistingPivot($recipient->id, ['role' => 'admin']);
        $originalRoles = [
            $creator->id => $group->roleFor($creator->id),
            $otherMember->id => $group->roleFor($otherMember->id),
        ];
        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/transfer-ownership', ['user_id' => $recipient->id])
            ->assertStatus(202);

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/conversations/'.$group->id.'/leave')->assertUnauthorized();
        $this->actingAs($recipient)->postJson('/api/conversations/'.$group->id.'/leave')->assertOk();

        $offer = $group->ownershipTransfers()->latest('id')->firstOrFail();
        $this->assertSame('cancelled', $offer->status);
        $this->assertSame($creator->id, $group->fresh()->created_by);
        $this->assertSame($originalRoles[$creator->id], $group->fresh()->roleFor($creator->id));
        $this->assertSame($originalRoles[$otherMember->id], $group->fresh()->roleFor($otherMember->id));
        $this->assertFalse($group->fresh()->isMember($recipient->id));

        Event::assertDispatched(OwnershipTransferCancelled::class, function (OwnershipTransferCancelled $event) use ($group, $creator, $recipient) {
            return $event->broadcastWith() === [
                'conversation_id' => $group->id,
                'requested_by_id' => $creator->id,
                'target_id' => $recipient->id,
            ] && collect($event->broadcastOn())->pluck('name')->all() === [
                'private-user.'.$creator->id,
                'private-user.'.$recipient->id,
            ];
        });

        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/transfer-ownership', ['user_id' => $otherMember->id])
            ->assertStatus(202);
        $this->assertSame('pending', $group->ownershipTransfers()->latest('id')->firstOrFail()->status);
    }

    public function test_removing_pending_transfer_recipient_cancels_offer_without_changing_owner_or_roles(): void
    {
        Event::fake();
        [$group, $creator, $recipient, $otherMember] = $this->makeGroup();
        $group->participants()->updateExistingPivot($recipient->id, ['role' => 'admin']);
        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/transfer-ownership', ['user_id' => $recipient->id])
            ->assertStatus(202);

        $this->app['auth']->forgetGuards();
        $this->deleteJson('/api/conversations/'.$group->id.'/participants/'.$recipient->id)->assertUnauthorized();
        $this->actingAs($otherMember)->deleteJson('/api/conversations/'.$group->id.'/participants/'.$recipient->id)->assertForbidden();
        $this->assertSame('pending', $group->ownershipTransfers()->latest('id')->firstOrFail()->status);
        $this->actingAs($creator)->deleteJson('/api/conversations/'.$group->id.'/participants/'.$recipient->id)->assertOk();

        $offer = $group->ownershipTransfers()->latest('id')->firstOrFail();
        $this->assertSame('cancelled', $offer->status);
        $this->assertSame($creator->id, $group->fresh()->created_by);
        $this->assertSame('creator', $group->fresh()->roleFor($creator->id));
        $this->assertSame('member', $group->fresh()->roleFor($otherMember->id));
        $this->assertFalse($group->fresh()->isMember($recipient->id));
        Event::assertDispatched(OwnershipTransferCancelled::class, function (OwnershipTransferCancelled $event) use ($group, $creator, $recipient) {
            return $event->broadcastWith() === [
                'conversation_id' => $group->id,
                'requested_by_id' => $creator->id,
                'target_id' => $recipient->id,
            ] && collect($event->broadcastOn())->pluck('name')->all() === [
                'private-user.'.$creator->id,
                'private-user.'.$recipient->id,
            ];
        });

        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/transfer-ownership', ['user_id' => $otherMember->id])
            ->assertStatus(202);
        $this->assertSame('pending', $group->ownershipTransfers()->latest('id')->firstOrFail()->status);
    }

    public function test_leave_or_removal_of_non_recipient_keeps_pending_transfer(): void
    {
        Event::fake();
        [$group, $creator, $recipient, $leavingMember] = $this->makeGroup();
        $removedMember = User::factory()->create();
        $group->participants()->attach($removedMember->id, ['role' => 'member']);
        $group->participants()->updateExistingPivot($recipient->id, ['role' => 'admin']);
        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/transfer-ownership', ['user_id' => $recipient->id])
            ->assertStatus(202);

        $this->actingAs($leavingMember)->postJson('/api/conversations/'.$group->id.'/leave')->assertOk();
        $this->actingAs($creator)->deleteJson('/api/conversations/'.$group->id.'/participants/'.$removedMember->id)->assertOk();

        $this->assertSame('pending', $group->ownershipTransfers()->latest('id')->firstOrFail()->status);
        $this->assertSame($creator->id, $group->fresh()->created_by);
        $this->assertSame('creator', $group->fresh()->roleFor($creator->id));
        $this->assertSame('admin', $group->fresh()->roleFor($recipient->id));
        $this->assertTrue($group->fresh()->isMember($recipient->id));
        Event::assertNotDispatched(OwnershipTransferCancelled::class);
    }

    public function test_archiving_preserves_membership_and_blocks_new_messages(): void
    {
        [$group, $creator, $member] = $this->makeGroup();
        $this->actingAs($member)->postJson('/api/conversations/'.$group->id.'/archive')->assertForbidden();
        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/archive')->assertOk();
        $this->actingAs($member)->postJson('/api/conversations/'.$group->id.'/messages', ['content' => 'No debe enviarse'])->assertForbidden();
        $this->assertDatabaseHas('conversation_participants', ['conversation_id' => $group->id, 'user_id' => $member->id]);
    }

    public function test_creator_only_archive_is_rechecked_after_ownership_transfer(): void
    {
        [$group, $creator, $newCreator] = $this->makeGroup();

        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/transfer-ownership', [
            'user_id' => $newCreator->id,
        ])->assertStatus(202);
        $this->actingAs($newCreator)->postJson('/api/conversations/'.$group->id.'/transfer-ownership/accept')->assertOk();

        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/archive')->assertForbidden();
        $this->assertNull($group->fresh()->archived_at);
        $this->actingAs($newCreator)->postJson('/api/conversations/'.$group->id.'/archive')->assertOk();
    }

    public function test_group_mutations_reject_revoked_manager_and_archived_group_without_orphan_avatar(): void
    {
        Storage::fake('local');
        [$group, $creator, $admin] = $this->makeGroup();
        $group->participants()->updateExistingPivot($admin->id, ['role' => 'admin']);
        $this->actingAs($creator)->patchJson('/api/conversations/'.$group->id.'/participants/'.$admin->id.'/role', [
            'role' => 'member',
        ])->assertOk();

        $this->actingAs($admin)->patchJson('/api/conversations/'.$group->id, ['name' => 'No autorizado'])->assertForbidden();
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/rQAAAABJRU5ErkJggg==');
        $this->actingAs($admin)->post('/api/conversations/'.$group->id.'/avatar', [
            'avatar' => UploadedFile::fake()->createWithContent('avatar.png', $png),
        ])->assertForbidden();
        $this->assertSame([], Storage::disk('local')->allFiles('group-avatars'));

        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/archive')->assertOk();
        $this->actingAs($creator)->patchJson('/api/conversations/'.$group->id, ['name' => 'Tampoco'])->assertForbidden();
        $this->actingAs($creator)->post('/api/conversations/'.$group->id.'/avatar', [
            'avatar' => UploadedFile::fake()->createWithContent('avatar.png', $png),
        ])->assertForbidden();
        $this->assertSame([], Storage::disk('local')->allFiles('group-avatars'));
        $this->assertSame('Pruebas', $group->fresh()->name);
    }

    public function test_reply_must_reference_visible_message_in_same_conversation(): void
    {
        [$group, $creator, $member] = $this->makeGroup();
        $other = Conversation::create(['is_group' => false, 'created_by' => $creator->id]);
        $other->participants()->attach([$creator->id, User::factory()->create()->id]);
        $source = Message::create(['conversation_id' => $other->id, 'user_id' => $creator->id, 'content' => 'Privado']);
        $this->actingAs($member)->postJson('/api/conversations/'.$group->id.'/messages', [
            'content' => 'Respuesta', 'reply_to_message_id' => $source->id,
        ])->assertUnprocessable();
    }

    public function test_private_avatar_accepts_exact_limit_and_rejects_larger_or_mismatched_images(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/rQAAAABJRU5ErkJggg==');
        $exact = UploadedFile::fake()->createWithContent('avatar.png', $png.str_repeat('A', 5242880 - strlen($png)));
        $this->actingAs($user)->post('/api/profile/avatar', ['avatar' => $exact])
            ->assertOk()->assertJsonPath('avatar_url', '/api/users/'.$user->id.'/avatar');
        $this->assertStringStartsWith('profile-avatars/', $user->fresh()->avatar);
        $tooLarge = UploadedFile::fake()->createWithContent('large.png', $png.str_repeat('A', 5242881 - strlen($png)));
        $this->actingAs($user)->post('/api/profile/avatar', ['avatar' => $tooLarge])->assertUnprocessable();
        $mismatch = UploadedFile::fake()->createWithContent('fake.jpg', 'texto no es JPEG');
        $this->actingAs($user)->post('/api/profile/avatar', ['avatar' => $mismatch])->assertUnprocessable();
    }

    public function test_private_text_attachment_is_hidden_and_download_requires_membership(): void
    {
        Storage::fake('local');
        [$group, $creator, , $member, $outsider] = $this->makeGroup();
        $file = UploadedFile::fake()->createWithContent('nota.txt', 'texto UTF-8');
        $response = $this->actingAs($creator)->post('/api/conversations/'.$group->id.'/messages', [
            'caption' => 'caption', 'attachment' => $file,
        ]);
        $response->assertCreated()->assertJsonMissingPath('attachment.storage_key');
        $messageId = $response->json('id');
        $this->actingAs($outsider)->getJson('/api/messages/'.$messageId.'/attachment')->assertForbidden();
        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/archive')->assertOk();
        $this->actingAs($member)->get('/api/messages/'.$messageId.'/attachment')->assertOk();
        $this->actingAs($creator)->postJson('/api/conversations/'.$group->id.'/messages', ['file_path' => 'private/path'])->assertUnprocessable();
        $this->assertDatabaseHas('message_attachments', ['message_id' => $messageId, 'mime_type' => 'text/plain']);
        $this->assertDatabaseCount('messages', 1);
    }

    public function test_multipart_caption_is_saved_as_message_content_and_json_content_remains_compatible(): void
    {
        Storage::fake('local');
        [$group, $creator] = $this->makeGroup();

        $upload = UploadedFile::fake()->createWithContent('nota.txt', 'texto del adjunto');
        $this->actingAs($creator)->post('/api/conversations/'.$group->id.'/messages', [
            'attachment' => $upload,
            'caption' => '  Texto adjunto  ',
        ])->assertCreated()
            ->assertJsonPath('content', 'Texto adjunto')
            ->assertJsonPath('attachment.name', 'nota.txt');

        $this->postJson('/api/conversations/'.$group->id.'/messages', [
            'content' => 'Mensaje JSON compatible',
        ])->assertCreated()->assertJsonPath('content', 'Mensaje JSON compatible');

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $group->id,
            'user_id' => $creator->id,
            'content' => 'Texto adjunto',
        ]);
        $this->assertDatabaseHas('messages', [
            'conversation_id' => $group->id,
            'user_id' => $creator->id,
            'content' => 'Mensaje JSON compatible',
        ]);
    }

    public function test_attachment_rejects_unapproved_extensions_without_orphan_message_or_file(): void
    {
        Storage::fake('local');
        [$group, $creator] = $this->makeGroup();
        $executable = UploadedFile::fake()->createWithContent('program.exe', 'MZ executable-like content');
        $this->actingAs($creator)->post('/api/conversations/'.$group->id.'/messages', ['attachment' => $executable])->assertUnprocessable();
        $spoofed = UploadedFile::fake()->createWithContent('photo.jpg', 'plain text pretending to be JPEG');
        $this->post('/api/conversations/'.$group->id.'/messages', ['attachment' => $spoofed])->assertUnprocessable();
        $this->assertDatabaseCount('messages', 0);
        $this->assertDatabaseCount('message_attachments', 0);
        $this->assertSame([], Storage::disk('local')->allFiles('message-attachments'));
    }

    private function makeGroup(): array
    {
        $creator = User::factory()->create();
        $admin = User::factory()->create();
        $member = User::factory()->create();
        $outsider = User::factory()->create();
        $group = Conversation::create(['name' => 'Pruebas', 'is_group' => true, 'created_by' => $creator->id]);
        $group->participants()->attach($creator->id, ['role' => 'creator']);
        $group->participants()->attach($admin->id, ['role' => 'member']);
        $group->participants()->attach($member->id, ['role' => 'member']);
        return [$group, $creator, $admin, $member, $outsider];
    }
}
