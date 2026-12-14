<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Controllers\SharesController as WebSharesController;
use App\Http\Controllers\UploadsController;
use App\Models\File;
use App\Models\Share;
use App\Models\UploadSession;
use App\Models\User;
use App\Services\SettingsService;
use App\Support\ApiTokens;
use App\Support\ExpiresIn;
use App\Utils\FileHelper;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Shares, for scripts that sign in with a personal API token.
 *
 * A token only ever reaches its owner's shares, also when the owner is an
 * admin. Creating, expiring, limiting and deleting are handed to the same
 * controllers the web app uses, so the rules can't drift apart.
 */
class SharesController extends Controller
{
    private const MAX_FILES = 500;
    private const MAX_RECIPIENTS = 20;

    /**
     * The token owner's shares, newest first.
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $perPage = max(1, min(100, (int) $request->query('per_page', 25)));

        $query = $this->sharesOf($user)->with(['files', 'invite'])->orderBy('created_at', 'desc')->orderBy('id', 'desc');
        if (!$request->boolean('include_deleted')) {
            $query->where('status', '!=', 'deleted');
        }

        $page = $query->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'message' => 'Shares',
            'data' => [
                'shares' => collect($page->items())->map(fn (Share $share) => ShareData::from($share, $request, $user)),
                'pagination' => [
                    'page' => $page->currentPage(),
                    'per_page' => $page->perPage(),
                    'total' => $page->total(),
                    'last_page' => $page->lastPage(),
                ],
            ],
        ]);
    }

    public function show(Request $request, $id)
    {
        $share = $this->findShare($request->user(), $id);
        if (!$share) {
            return $this->notFound();
        }

        return $this->shareResponse($share, $request, 'Share found');
    }

    /**
     * Create a share from files sent in this request ("file" or "files[]"),
     * or from uploads already sent through tusd ("upload_ids[]").
     */
    public function store(Request $request, SettingsService $settings)
    {
        $user = $request->user();

        // Checked again by the code that builds the share. Asked here first
        // so nothing is written to disk for a request that will be refused.
        if ($user->isRestricted()) {
            return $this->error(403, 'Restricted users cannot create shares');
        }

        // PHP drops the whole body when it is over post_max_size, which
        // would otherwise look like a request with no files in it.
        if (empty($request->all()) && empty($request->allFiles()) && (int) $request->server('CONTENT_LENGTH') > 0) {
            return $this->error(413, 'The request is larger than this server accepts in one go. Upload large files through the resumable upload endpoint instead.');
        }

        $files = array_merge(Arr::wrap($request->file('file')), Arr::wrap($request->file('files')));
        $uploadIds = $request->input('upload_ids', []);

        $validator = Validator::make($request->all(), [
            'name' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:500'],
            'expires_in' => ['nullable', 'string', 'max:20'],
            'expires_at' => ['nullable', 'date'],
            'password' => ['nullable', 'string', 'max:255'],
            'download_limit' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'upload_ids' => ['nullable', 'array', 'max:' . self::MAX_FILES],
            // tusd's own IDs. Anything else can't be one of this user's uploads.
            'upload_ids.*' => ['required', 'string', 'regex:/^[a-f0-9]{1,64}$/i', 'distinct'],
            'recipients' => ['nullable', 'array', 'max:' . self::MAX_RECIPIENTS],
            'recipients.*.email' => ['required', 'email', 'max:255'],
            'recipients.*.name' => ['nullable', 'string', 'max:255'],
        ]);

        $validator->after(function ($validator) use ($request, $files, $uploadIds) {
            if (empty($files) && empty($uploadIds)) {
                $validator->errors()->add('file', 'Send a file, several files[] or upload_ids[].');
            }
            if (!empty($files) && !empty($uploadIds)) {
                $validator->errors()->add('upload_ids', 'Send files or upload_ids, not both.');
            }
            if (count($files) > self::MAX_FILES) {
                $validator->errors()->add('files', 'Too many files. The most in one share is ' . self::MAX_FILES . '.');
            }
            if ($request->filled('expires_in') && $request->filled('expires_at')) {
                $validator->errors()->add('expires_in', 'Send expires_in or expires_at, not both.');
            }
            if ($request->filled('expires_in') && ExpiresIn::seconds($request->input('expires_in')) === null) {
                $validator->errors()->add('expires_in', 'expires_in must be a number and a unit, such as 30m, 12h, 7d or 2w.');
            }
            foreach ($files as $file) {
                if (!$file instanceof UploadedFile || !$file->isValid()) {
                    $validator->errors()->add('file', $file instanceof UploadedFile ? $file->getErrorMessage() : 'Not a file upload.');
                }
            }
        });

        if ($validator->fails()) {
            return $this->validationFailed($validator);
        }

        $expiresAt = $this->expiryFor($request, $settings);
        if ($expiresAt instanceof JsonResponse) {
            return $expiresAt;
        }

        // Uploads sent through tusd were measured against the limit when
        // they started. Files in this request are measured here.
        $maxSize = $settings->getMaxUploadSize();
        $totalSize = array_sum(array_map(fn (UploadedFile $file) => (int) $file->getSize(), $files));
        if ($maxSize && $totalSize > $maxSize) {
            return response()->json([
                'status' => 'error',
                'message' => 'The files are larger than the maximum share size',
                'data' => ['max_share_size' => $maxSize],
            ], 413);
        }

        $staged = !empty($files);
        if ($staged) {
            $uploadIds = $this->stageFiles($user, $files);
        }

        // From here on it is the web app's own code: it moves the uploads
        // into a new share, applies the rest of its rules and sends the
        // emails.
        $inner = Request::create('/api/uploads/create-share-from-uploads', 'POST', array_filter([
            'upload_id' => $uploadIds[0],
            'uploadIds' => array_values($uploadIds),
            'name' => $request->input('name'),
            'description' => $request->input('description'),
            'expiry_date' => $expiresAt->toIso8601String(),
            'password' => $request->input('password'),
            'password_confirm' => $request->input('password'),
            'recipients' => $this->recipients($request),
        ], fn ($value) => $value !== null && $value !== '' && $value !== []));
        $inner->attributes->set(ApiTokens::REQUEST_FLAG, true);

        try {
            $response = app(UploadsController::class)->createShareFromUploads($inner);
        } catch (\Throwable $e) {
            if ($staged) {
                $this->discardStaged($user, $uploadIds);
            }
            throw $e;
        }

        $shareId = $response->getData(true)['data']['share']['id'] ?? null;
        if ($response->getStatusCode() !== 200 || !$shareId) {
            if ($staged) {
                $this->discardStaged($user, $uploadIds);
            }
            return $response;
        }

        $share = Share::with('files')->find($shareId);
        if ($request->filled('download_limit')) {
            $share->download_limit = (int) $request->input('download_limit');
            $share->save();
        }

        $data = ShareData::from($share, $request, $user);

        return response()->json([
            'status' => 'success',
            'message' => 'Share created',
            // Also at the top level, so upload tools that read one field
            // from the response (ShareX and friends) can find the link.
            'url' => $data['url'],
            'data' => ['share' => $data],
        ], 201);
    }

    public function expire(Request $request, $id)
    {
        $share = $this->findShare($request->user(), $id);
        if (!$share) {
            return $this->notFound();
        }

        return $this->passOn(app(WebSharesController::class)->expire($share->id), $share, $request, 'Share expired');
    }

    /**
     * Move the expiry date. expires_in is added to the current expiry date
     * (or to now, if the share has already expired); expires_at sets a date.
     * The web app lets admins go past the maximum expiry time. A token
     * doesn't, so this is not handed to the web controller.
     */
    public function extend(Request $request, $id, SettingsService $settings)
    {
        $share = $this->findShare($request->user(), $id);
        if (!$share) {
            return $this->notFound();
        }

        if ($share->isGone()) {
            return $this->error(422, 'Share is pending deletion or deleted');
        }

        $validator = Validator::make($request->all(), [
            'expires_in' => ['nullable', 'string', 'max:20'],
            'expires_at' => ['nullable', 'date'],
        ]);
        if ($validator->fails()) {
            return $this->validationFailed($validator);
        }

        if ($request->filled('expires_at') && $request->filled('expires_in')) {
            return $this->error(422, 'Send expires_in or expires_at, not both.');
        }

        if ($request->filled('expires_at')) {
            $newExpiry = Carbon::parse((string) $request->input('expires_at'));
            if ($newExpiry->isPast()) {
                return $this->error(422, 'expires_at must be in the future');
            }
        } else {
            $base = ($share->expires_at !== null && $share->expires_at > Carbon::now()) ? $share->expires_at : Carbon::now();
            $newExpiry = ExpiresIn::from($request->input('expires_in', '7d'), $base);
            if (!$newExpiry) {
                return $this->error(422, 'expires_in must be a number and a unit, such as 30m, 12h, 7d or 2w.');
            }
        }

        if ($problem = $this->expiryProblem($newExpiry, $settings)) {
            return $problem;
        }

        $share->expires_at = $newExpiry;
        $share->save();

        return $this->shareResponse($share, $request, 'Share extended');
    }

    /**
     * Set how many times the share can be downloaded. A null download_limit
     * removes the limit.
     */
    public function downloadLimit(Request $request, $id)
    {
        $share = $this->findShare($request->user(), $id);
        if (!$share) {
            return $this->notFound();
        }

        $validator = Validator::make($request->all(), [
            'download_limit' => ['present', 'nullable', 'integer', 'min:1', 'max:1000000'],
        ]);
        if ($validator->fails()) {
            return $this->validationFailed($validator);
        }

        $limit = $request->input('download_limit');
        $inner = Request::create('/', 'POST', ['amount' => $limit === null ? -1 : (int) $limit]);

        return $this->passOn(
            app(WebSharesController::class)->setDownloadLimit($share->id, $inner),
            $share,
            $request,
            'Download limit set'
        );
    }

    /**
     * Delete a share the way the web app does: the link stops working at
     * once and the files are removed by the cleanup job. Calling it again
     * on a share whose files are already gone removes the record as well.
     */
    public function destroy(Request $request, $id)
    {
        $share = $this->findShare($request->user(), $id);
        if (!$share) {
            return $this->notFound();
        }

        if ($share->status === 'deleted') {
            return app(WebSharesController::class)->purgeShare($share->id);
        }

        if ($share->status === 'pending_deletion') {
            return $this->shareResponse($share, $request, 'Share is already marked for deletion');
        }

        return $this->passOn(
            app(WebSharesController::class)->requestDeletion($share->id),
            $share,
            $request,
            'Share marked for deletion'
        );
    }

    /**
     * The shares a user sees under My Shares: their own, and the ones other
     * people uploaded in answer to their reverse share invites. Unlike the
     * web app, being an admin adds nothing.
     */
    private function sharesOf(User $user)
    {
        return Share::where(function ($query) use ($user) {
            $query->where('user_id', $user->id)
                ->orWhereHas('invite', fn ($invite) => $invite->where('user_id', $user->id));
        });
    }

    private function findShare(User $user, $id): ?Share
    {
        if (!ctype_digit((string) $id)) {
            return null;
        }

        return $this->sharesOf($user)->where('id', (int) $id)->with('files')->first();
    }

    /**
     * When the new share expires: what the request asks for, or the default
     * expiry time from the settings. A JSON error if that is in the past or
     * past the maximum.
     */
    private function expiryFor(Request $request, SettingsService $settings): Carbon|JsonResponse
    {
        if ($request->filled('expires_at')) {
            $expiresAt = Carbon::parse((string) $request->input('expires_at'));
            if ($expiresAt->isPast()) {
                return $this->error(422, 'expires_at must be in the future');
            }
        } elseif ($request->filled('expires_in')) {
            $expiresAt = ExpiresIn::from($request->input('expires_in'));
        } else {
            $days = (int) ($settings->get('default_expiry_time') ?: 7);
            $max = $settings->get('max_expiry_time');
            $expiresAt = Carbon::now()->addDays($max ? min($days, (int) $max) : $days);
        }

        return $this->expiryProblem($expiresAt, $settings) ?? $expiresAt;
    }

    /**
     * The maximum expiry time applies to every token, an admin's included.
     */
    private function expiryProblem(Carbon $expiresAt, SettingsService $settings): ?JsonResponse
    {
        if ($expiresAt > Carbon::now()->addYears(10)) {
            return $this->error(422, 'Date is too far in the future');
        }

        $maxDays = $settings->get('max_expiry_time');
        if ($maxDays !== null && $expiresAt > Carbon::now()->addDays((int) $maxDays)->addMinute()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Date exceeds maximum allowed expiry time',
                'data' => ['max_expiry_days' => (int) $maxDays],
            ], 422);
        }

        return null;
    }

    /**
     * Recipients as the web app expects them: a name and an email each.
     */
    private function recipients(Request $request): array
    {
        return collect($request->input('recipients', []))
            ->filter(fn ($recipient) => is_array($recipient) && !empty($recipient['email']))
            ->map(fn ($recipient) => [
                'name' => $recipient['name'] ?? $recipient['email'],
                'email' => strtolower(trim($recipient['email'])),
            ])
            ->values()
            ->all();
    }

    /**
     * Put the request's files where tusd puts a finished upload, with the
     * same File and UploadSession records its post-finish hook writes. The
     * share is then built from them like any other upload. Returns the
     * upload IDs.
     */
    private function stageFiles(User $user, array $files): array
    {
        $directory = storage_path('app/uploads');
        if (!is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        $uploadIds = [];
        $usedNames = [];

        $uploadId = null;
        $file = null;

        try {
            foreach ($files as $upload) {
                $file = null;
                $uploadId = bin2hex(random_bytes(16));
                $originalName = $upload->getClientOriginalName();
                $name = $this->uniqueName(FileHelper::sanitizeFilename($originalName), $usedNames);
                $size = (int) $upload->getSize();
                $type = $upload->getClientMimeType() ?: 'application/octet-stream';

                $upload->move($directory, $uploadId);

                $file = File::create([
                    'name' => $name,
                    'original_name' => $originalName,
                    'type' => $type,
                    'size' => $size,
                    'temp_path' => 'uploads/' . $uploadId,
                    'storage_id' => Str::uuid()->toString(),
                ]);

                UploadSession::create([
                    'upload_id' => $uploadId,
                    'user_id' => $user->id,
                    'filename' => $originalName,
                    'filesize' => $size,
                    'filetype' => $type,
                    'total_chunks' => 1,
                    'chunks_received' => 1,
                    'status' => 'complete',
                    'file_id' => $file->id,
                ]);

                $uploadIds[] = $uploadId;
            }
        } catch (\Throwable $e) {
            // Don't leave the files that did get through lying in the
            // uploads folder, where they would count against the user.
            if ($uploadId !== null) {
                @unlink($directory . '/' . $uploadId);
            }
            $file?->delete();
            $this->discardStaged($user, $uploadIds);
            throw $e;
        }

        return $uploadIds;
    }

    /**
     * All of these files land in one folder, so two with the same name
     * would overwrite each other. The second becomes "name (2).ext".
     */
    private function uniqueName(string $name, array &$used): string
    {
        $candidate = $name;
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $stem = $extension === '' ? $name : substr($name, 0, -strlen($extension) - 1);

        for ($n = 2; isset($used[strtolower($candidate)]); $n++) {
            $candidate = $stem . ' (' . $n . ')' . ($extension === '' ? '' : '.' . $extension);
        }

        $used[strtolower($candidate)] = true;

        return $candidate;
    }

    /**
     * Remove staged files whose share was not created.
     */
    private function discardStaged(User $user, array $uploadIds): void
    {
        $sessions = UploadSession::whereIn('upload_id', $uploadIds)->where('user_id', $user->id)->get();

        foreach ($sessions as $session) {
            File::where('id', $session->file_id)->whereNull('share_id')->delete();
            @unlink(storage_path('app/uploads/' . $session->upload_id));
            $session->delete();
        }
    }

    /**
     * Answer with our own share format when the web controller succeeded,
     * and with its error when it didn't.
     */
    private function passOn(JsonResponse $response, Share $share, Request $request, string $message): JsonResponse
    {
        if ($response->getStatusCode() !== 200) {
            return $response;
        }

        return $this->shareResponse($share, $request, $message);
    }

    private function shareResponse(Share $share, Request $request, string $message): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'message' => $message,
            'data' => ['share' => ShareData::from($share->fresh(['files']), $request, $request->user())],
        ]);
    }

    private function validationFailed($validator): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'message' => 'Validation failed',
            'data' => ['errors' => $validator->errors()],
        ], 422);
    }

    private function notFound(): JsonResponse
    {
        return $this->error(404, 'Share not found');
    }

    private function error(int $status, string $message): JsonResponse
    {
        return response()->json(['status' => 'error', 'message' => $message], $status);
    }
}
