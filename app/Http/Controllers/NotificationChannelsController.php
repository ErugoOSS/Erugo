<?php

namespace App\Http\Controllers;

use App\Models\NotificationChannel;
use App\Models\User;
use App\Services\Notifications\AddressGuard;
use App\Services\Notifications\ChannelSender;
use App\Services\Notifications\ChannelTypes;
use App\Services\Notifications\NotificationEvents;
use App\Services\SettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Notification channels: your own, and (for admins) the server-wide ones.
 *
 * Both sets go through the same code. The "instance" methods work on
 * channels with no user_id, and their routes are behind AdminMiddleware.
 */
class NotificationChannelsController extends Controller
{
    public function index(): JsonResponse
    {
        return $this->list(false);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->create($request, false);
    }

    public function update(Request $request, $id): JsonResponse
    {
        return $this->change($request, $id, false);
    }

    public function destroy($id): JsonResponse
    {
        return $this->remove($id, false);
    }

    public function test($id): JsonResponse
    {
        return $this->sendTest($id, false);
    }

    public function testDraft(Request $request): JsonResponse
    {
        return $this->sendDraftTest($request, false);
    }

    public function instanceIndex(): JsonResponse
    {
        return $this->list(true);
    }

    public function instanceStore(Request $request): JsonResponse
    {
        return $this->create($request, true);
    }

    public function instanceUpdate(Request $request, $id): JsonResponse
    {
        return $this->change($request, $id, true);
    }

    public function instanceDestroy($id): JsonResponse
    {
        return $this->remove($id, true);
    }

    public function instanceTest($id): JsonResponse
    {
        return $this->sendTest($id, true);
    }

    public function instanceTestDraft(Request $request): JsonResponse
    {
        return $this->sendDraftTest($request, true);
    }

    private function list(bool $instance): JsonResponse
    {
        $user = Auth::user();
        if ($refusal = $this->refuseAccount($user)) {
            return $refusal;
        }

        $channels = $this->owned($user, $instance)->orderBy('name')->orderBy('id')->get();

        return response()->json([
            'status' => 'success',
            'message' => 'Notification channels',
            'data' => [
                'channels' => $channels->map->toApi()->values(),
                'types' => ChannelTypes::describe(),
                'events' => NotificationEvents::ALL,
                'max_channels' => NotificationChannel::MAX_PER_OWNER,
                // False when the admin has turned channels off for users.
                // What they already have is still listed so they can delete it.
                'can_manage' => $instance || NotificationChannel::userMayUseChannels($user),
                'private_addresses_allowed' => $instance || $this->mayTargetPrivate($user),
            ],
        ]);
    }

    private function create(Request $request, bool $instance): JsonResponse
    {
        $user = Auth::user();
        if ($refusal = $this->refuseAccount($user) ?? $this->refuseIfTurnedOff($user, $instance)) {
            return $refusal;
        }

        if ($this->owned($user, $instance)->count() >= NotificationChannel::MAX_PER_OWNER) {
            return $this->error('You can have up to ' . NotificationChannel::MAX_PER_OWNER . ' notification channels.', 422, 'CHANNEL_LIMIT_REACHED');
        }

        $validator = Validator::make($request->all(), [
            'type' => ['required', 'string', Rule::in(ChannelTypes::TYPES)],
        ] + $this->commonRules(true));
        if ($validator->fails()) {
            return $this->validationError($validator->errors()->toArray());
        }

        [$config, $errors] = $this->submittedConfig($request, $user, $instance, null);
        if ($errors) {
            return $this->validationError($this->prefixed($errors));
        }

        $channel = new NotificationChannel([
            'name' => trim($request->input('name')),
            'type' => $request->input('type'),
            'config' => $config,
            'events' => array_values(array_unique($request->input('events'))),
            'enabled' => $request->boolean('enabled', true),
        ]);
        // Not fillable, so a request can never choose whose channel this is.
        $channel->user_id = $instance ? null : $user->id;
        $channel->save();

        return response()->json([
            'status' => 'success',
            'message' => 'Notification channel created',
            'data' => ['channel' => $channel->toApi()],
        ], 201);
    }

    private function change(Request $request, $id, bool $instance): JsonResponse
    {
        $user = Auth::user();
        if ($refusal = $this->refuseAccount($user) ?? $this->refuseIfTurnedOff($user, $instance)) {
            return $refusal;
        }

        $channel = $this->owned($user, $instance)->find($id);
        if (!$channel) {
            return $this->error('Notification channel not found', 404);
        }

        $validator = Validator::make($request->all(), $this->commonRules(false) + [
            'clear_secrets' => ['sometimes', 'array'],
            'clear_secrets.*' => ['string'],
        ]);
        if ($validator->fails()) {
            return $this->validationError($validator->errors()->toArray());
        }

        // The type can't be changed. A different type has different settings,
        // so that would really be a new channel.
        if ($request->has('config') || $request->has('clear_secrets')) {
            [$config, $errors] = $this->submittedConfig($request, $user, $instance, $channel);
            if ($errors) {
                return $this->validationError($this->prefixed($errors));
            }
            $channel->config = $config;
        }

        if ($request->has('name')) {
            $channel->name = trim($request->input('name'));
        }
        if ($request->has('events')) {
            $channel->events = array_values(array_unique($request->input('events')));
        }
        if ($request->has('enabled')) {
            $channel->enabled = $request->boolean('enabled');
        }
        $channel->save();

        return response()->json([
            'status' => 'success',
            'message' => 'Notification channel updated',
            'data' => ['channel' => $channel->toApi()],
        ]);
    }

    private function remove($id, bool $instance): JsonResponse
    {
        $user = Auth::user();
        if ($refusal = $this->refuseAccount($user)) {
            return $refusal;
        }

        $channel = $this->owned($user, $instance)->find($id);
        if (!$channel) {
            return $this->error('Notification channel not found', 404);
        }

        $channel->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Notification channel deleted',
        ]);
    }

    /**
     * Send a test message now, without the queue, so the answer can say
     * whether it arrived.
     */
    private function sendTest($id, bool $instance): JsonResponse
    {
        $user = Auth::user();
        if ($refusal = $this->refuseAccount($user) ?? $this->refuseIfTurnedOff($user, $instance)) {
            return $refusal;
        }

        $channel = $this->owned($user, $instance)->with('user')->find($id);
        if (!$channel) {
            return $this->error('Notification channel not found', 404);
        }

        $result = app(ChannelSender::class)->send(
            $channel,
            NotificationEvents::testMessage($user),
            (string) Str::uuid()
        );

        if (!$result['ok']) {
            return response()->json([
                'status' => 'error',
                'code' => 'TEST_FAILED',
                'message' => 'The test could not be sent: ' . $result['error'],
                'data' => ['channel' => $channel->toApi()],
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Test notification sent',
            'data' => ['channel' => $channel->toApi()],
        ]);
    }

    /**
     * Send a test for what is in the form, before it is saved. Nothing is
     * stored.
     *
     * The settings go through the same checks as a save. With channel_id the
     * request is about that channel's unsaved edits, so a secret left blank
     * means the saved one, and the rule about typing a sent secret in again
     * when the address changes still holds. Without that rule this would be
     * a way to have a saved token sent to an address of your choosing.
     */
    private function sendDraftTest(Request $request, bool $instance): JsonResponse
    {
        $user = Auth::user();
        if ($refusal = $this->refuseAccount($user) ?? $this->refuseIfTurnedOff($user, $instance)) {
            return $refusal;
        }

        $channel = null;
        if ($request->filled('channel_id')) {
            // find() given a list returns a list, so anything but one id is
            // turned away here.
            $channelId = $request->input('channel_id');
            $channel = is_scalar($channelId) && ctype_digit((string) $channelId)
                ? $this->owned($user, $instance)->find((int) $channelId)
                : null;
            if (!$channel) {
                return $this->error('Notification channel not found', 404);
            }
        }

        // The name and events aren't needed to send a test, but if the form
        // sends them they are held to the same rules as on a save.
        $validator = Validator::make($request->all(), [
            'type' => [$channel ? 'sometimes' : 'required', 'string', Rule::in(ChannelTypes::TYPES)],
            // May be empty: a saved Discord or Slack channel has nothing but
            // its address, and that is a secret the form leaves blank.
            'config' => ['present', 'array'],
        ] + $this->commonRules(false) + [
            'clear_secrets' => ['sometimes', 'array'],
            'clear_secrets.*' => ['string'],
        ]);
        if ($validator->fails()) {
            return $this->validationError($validator->errors()->toArray());
        }

        [$config, $errors] = $this->submittedConfig($request, $user, $instance, $channel);
        if ($errors) {
            return $this->validationError($this->prefixed($errors));
        }

        // Never saved. It only exists to be handed to the sender.
        $draft = new NotificationChannel([
            'name' => 'Test',
            'type' => $channel ? $channel->type : $request->input('type'),
            'config' => $config,
            'events' => [],
            'enabled' => true,
        ]);
        $draft->user_id = $instance ? null : $user->id;
        $draft->setRelation('user', $instance ? null : $user);

        $result = app(ChannelSender::class)->sendOnce(
            $draft,
            NotificationEvents::testMessage($user),
            (string) Str::uuid()
        );

        if (!$result['ok']) {
            return response()->json([
                'status' => 'error',
                'code' => 'TEST_FAILED',
                'message' => 'The test could not be sent: ' . $result['error'],
                'data' => ['error' => $result['error']],
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Test notification sent',
        ]);
    }

    /**
     * The config a request asks for, checked, and what is wrong with it.
     * Saving and the draft test both use this, so they can't drift apart.
     *
     * $channel is the channel being changed, or null for a new one. Settings
     * the request leaves out of an existing channel stay as they are.
     *
     * @return array{0:array<string,mixed>,1:array<string,string>}
     */
    private function submittedConfig(Request $request, User $user, bool $instance, ?NotificationChannel $channel): array
    {
        $input = (array) $request->input('config', []);

        if ($channel) {
            $stored = $channel->config ?? [];
            $visible = array_filter(
                $stored,
                fn ($name) => !(ChannelTypes::fields($channel->type)[$name]['secret'] ?? true),
                ARRAY_FILTER_USE_KEY
            );
            [$config, $errors] = ChannelTypes::buildConfig(
                $channel->type,
                array_merge($visible, $input),
                $stored,
                (array) $request->input('clear_secrets', [])
            );
        } else {
            [$config, $errors] = ChannelTypes::buildConfig((string) $request->input('type'), $input, null);
        }

        $errors = $errors ?: $this->addressErrors($config, $instance || $this->mayTargetPrivate($user));

        return [$config, $errors];
    }

    /**
     * The channels this request may touch: the server-wide ones, or the
     * signed-in user's own. Looking a channel up through this is what stops
     * one user reading or changing another's.
     */
    private function owned(User $user, bool $instance)
    {
        return $instance
            ? NotificationChannel::whereNull('user_id')
            : NotificationChannel::where('user_id', $user->id);
    }

    /**
     * Guests (reverse share invites) and restricted accounts can't have
     * channels at all.
     */
    private function refuseAccount(?User $user): ?JsonResponse
    {
        if (!$user) {
            return $this->error('Unauthorized', 401);
        }
        if ($user->is_guest || $user->isRestricted()) {
            return $this->error('This account cannot use notification channels', 403);
        }

        return null;
    }

    private function refuseIfTurnedOff(User $user, bool $instance): ?JsonResponse
    {
        if ($instance || NotificationChannel::userMayUseChannels($user)) {
            return null;
        }

        return $this->error('Notification channels are turned off for users on this server', 403, 'NOTIFICATION_CHANNELS_DISABLED');
    }

    private function mayTargetPrivate(User $user): bool
    {
        return $user->admin
            || app(SettingsService::class)->get(NotificationChannel::SETTING_ALLOW_PRIVATE) === true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function commonRules(bool $creating): array
    {
        $need = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$need, 'string', 'min:1', 'max:100'],
            'events' => [$need, 'array', 'min:1'],
            'events.*' => ['string', Rule::in(NotificationEvents::ALL)],
            'enabled' => ['sometimes', 'boolean'],
            'config' => [$need, 'array'],
        ];
    }

    /**
     * Check where the channel would send to. This is the save-time half of
     * the address rules. ChannelSender checks again on every send.
     *
     * @param array<string,mixed> $config
     * @return array<string,string>
     */
    private function addressErrors(array $config, bool $allowPrivate): array
    {
        $check = AddressGuard::check((string) ($config['url'] ?? ''), $allowPrivate);
        if ($check['ok']) {
            return [];
        }

        return ['url' => match ($check['reason']) {
            AddressGuard::BLOCKED => 'That address is on a private network. Only an admin can send notifications there.',
            AddressGuard::UNRESOLVED => 'That host name could not be found.',
            default => 'Enter a full http or https address, without a username or password in it.',
        }];
    }

    /**
     * @param array<string,string> $errors Keyed by config field.
     * @return array<string, list<string>>
     */
    private function prefixed(array $errors): array
    {
        $out = [];
        foreach ($errors as $field => $message) {
            $out['config.' . $field] = [$message];
        }

        return $out;
    }

    private function validationError(array $errors): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'message' => 'Validation failed',
            'data' => ['errors' => $errors],
        ], 422);
    }

    private function error(string $message, int $status, ?string $code = null): JsonResponse
    {
        return response()->json(array_filter([
            'status' => 'error',
            'code' => $code,
            'message' => $message,
        ]), $status);
    }
}
