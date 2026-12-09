<?php

namespace App\Http\Controllers;

use App\Models\Share;
use App\Services\ShareRecipients;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

/**
 * The share owner's side of "only recipients can download" (issue #374):
 * who the recipients are, adding and removing them, and the switch itself.
 *
 * Only the owner, or whoever asked for the share through a reverse share,
 * may change this. Admins can't: adding themselves would let them past the
 * one thing the setting promises.
 */
class ShareRecipientsController extends Controller
{
  public function index($shareId)
  {
    $share = $this->ownShare($shareId);

    return $this->state($share);
  }

  /** Add a recipient and email them the link. */
  public function store(Request $request, $shareId)
  {
    $share = $this->ownShare($shareId);

    $validator = Validator::make($request->all(), [
      'email' => ['required', 'email', 'max:255'],
      'name' => ['nullable', 'string', 'max:255'],
    ]);
    if ($validator->fails()) {
      return response()->json(['status' => 'error', 'message' => 'Validation failed', 'data' => ['errors' => $validator->errors()]], 422);
    }

    if ($share->isGone() || $share->isPastExpiry()) {
      return response()->json(['status' => 'error', 'message' => 'This share can no longer be downloaded'], 422);
    }

    if ($share->recipients()->count() >= ShareRecipients::MAX) {
      return response()->json(['status' => 'error', 'message' => 'This share has as many recipients as it can take'], 422);
    }

    $recipients = ShareRecipients::parse([$request->only('email', 'name')]);
    if (!$recipients) {
      return response()->json(['status' => 'error', 'message' => 'That email address can\'t be used'], 422);
    }
    ShareRecipients::addAndNotify($share, Auth::user(), $recipients);

    return $this->state($share);
  }

  /** Remove a recipient. Their link and any code they used stop working at once. */
  public function destroy($shareId, $recipientId)
  {
    $share = $this->ownShare($shareId);

    $recipient = $share->recipients()->where('id', $recipientId)->first();
    if (!$recipient) {
      throw new HttpResponseException($this->notFound());
    }

    if ($share->isRecipientsOnly() && $share->recipients()->count() === 1) {
      return response()->json([
        'status' => 'error',
        'message' => 'Turn off "only recipients can download" before removing the last recipient'
      ], 422);
    }

    $recipient->delete();

    return $this->state($share);
  }

  /** Switch "only recipients can download" on or off. */
  public function setRecipientsOnly(Request $request, $shareId)
  {
    $share = $this->ownShare($shareId);

    $validator = Validator::make($request->all(), ['enabled' => ['required', 'boolean']]);
    if ($validator->fails()) {
      return response()->json(['status' => 'error', 'message' => 'Validation failed', 'data' => ['errors' => $validator->errors()]], 422);
    }

    $enabled = $request->boolean('enabled');
    if ($enabled && !$share->recipients()->exists()) {
      return response()->json([
        'status' => 'error',
        'message' => 'Add at least one recipient to let only recipients download'
      ], 422);
    }

    $share->require_email = $enabled;
    $share->save();

    return $this->state($share);
  }

  /** The share, if the signed-in user owns it. Anyone else gets a 404, admins included. */
  private function ownShare($shareId): Share
  {
    $share = Share::find($shareId);
    if (!$share || !$share->isOwnedBy(Auth::user())) {
      throw new HttpResponseException($this->notFound());
    }

    return $share;
  }

  private function state(Share $share)
  {
    return response()->json([
      'status' => 'success',
      'data' => [
        'recipients_only' => $share->isRecipientsOnly(),
        'recipients' => $share->recipients()->orderBy('created_at')->orderBy('id')->get(['id', 'email', 'name']),
      ]
    ]);
  }

  private function notFound()
  {
    return response()->json(['status' => 'error', 'message' => 'Share not found'], 404);
  }
}
