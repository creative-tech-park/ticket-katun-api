<?php

use App\Models\OrganizationMember;
use App\Models\TicketBatch;
use App\Services\TicketOperations;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/**
 * Whatever an organizer's owner can do, a platform admin can do for them. Calls every organizer route
 * as the owner and as an admin (each in a transaction that is rolled back) and compares the answers.
 */
it('gives platform admins every organizer route', function (string $role) {
    Queue::fake();
    Storage::fake('local');
    Storage::fake('public');
    [$org, $owner] = $this->organization();
    $admin = $this->admin($role);
    $event = $this->event($org, [[100000, 20, 10]]);
    $this->staff($org, $event, 'seller');
    $gate = $this->gate($event);
    app(TicketOperations::class)->bulk($event, ['serial_to' => 12], 'activate', $owner);
    $ticket = $this->offlineTicket($event);
    $type = $event->ticketTypes()->first();
    $params = [
        'event' => $event->id, 'ticket' => $ticket->id, 'type' => $type->id, 'gate' => $gate->id,
        'batch' => TicketBatch::query()->where('event_id', $event->id)->value('id'),
        'id' => OrganizationMember::query()->withoutGlobalScopes()->where('organization_id', $org->id)->where('role', 'seller')->value('id'),
    ];
    $body = [
        'reason' => 'Asked by the organizer on the phone', 'note' => 'Check the ID', 'action' => 'activate', 'required' => true, 'ticket_ids' => [$ticket->id],
        'quantity' => 1, 'direction' => 'to_offline', 'ticket_type_id' => $type->id, 'name' => 'Name', 'name_bn' => 'নাম', 'name_en' => 'Name', 'price_paisa' => 100000,
        'status' => 'sales_paused', 'role' => 'seller', 'phone' => '01712340000', 'event_id' => $event->id, 'layout' => '1_per_a4',
    ];

    $different = [];
    $checked = 0;
    foreach (collect(app('router')->getRoutes())->filter(fn ($r) => str_starts_with($r->uri(), 'api/v1/organizer/')) as $route) {
        $uri = '/'.preg_replace_callback('/\{(\w+)\??\}/', fn ($m) => $params[$m[1]] ?? '1', $route->uri());
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $answers = [];
            foreach (['owner' => $owner, 'admin' => $admin] as $who => $account) {
                DB::beginTransaction();
                $r = $this->panel($account, $org->id)->json($method, $uri, $method === 'GET' ? [] : $body);
                $answers[$who] = $r->getStatusCode().' '.($r->baseResponse instanceof JsonResponse ? $r->json('error.code') : '');
                DB::rollBack();
            }
            $checked++;
            if ($answers['owner'] !== $answers['admin'] || $answers['admin'][0] === '5') {
                $different[] = "{$method} {$uri}: owner {$answers['owner']}, admin {$answers['admin']}";
            }
        }
    }
    expect($different)->toBe([])->and($checked)->toBeGreaterThan(60);
})->with(['super_admin', 'manager']);
