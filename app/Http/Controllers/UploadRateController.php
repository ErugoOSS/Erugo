<?php
namespace App\Http\Controllers;
use App\Models\UploadSession;
use App\Models\User;
use App\Services\ReverseShareFinalization;
use App\Services\PublicationJournal;
use App\Support\AuthTokens;
use Illuminate\Http\Request;

/** Internal loopback-only rate lookup used by the streaming tus proxy. */
class UploadRateController extends Controller
{
    public function __invoke(Request $request)
    {
        $secret = (string) config('services.tusd.hook_secret');
        if ($secret === '' || !hash_equals($secret, (string) ($request->getPassword() ?? $request->header('Hook-Secret')))) return response()->json([],403);
        $user = null;
        $snapshot = 0;
        $id = $request->input('upload_id');
        if ($id !== null) {
            if (!is_string($id) || !preg_match('/^[a-f0-9]+$/i', $id)) return response()->json([],400);
            if (PublicationJournal::protectsUpload($id)) return response()->json([],409);
            // Internal cancellation/concatenation guard does not change tusd's
            // handling of unknown or expired upload URLs.
            if ($request->boolean('guard_only')) return response()->json(['key'=>'guard','bytes_per_second'=>0]);
            // Post-create is asynchronous. Wait briefly for the actual owner;
            // never trust a rate or owner supplied by the upload client.
            for ($i=0; $i<20; $i++) {
                $session = UploadSession::where('upload_id',$id)->first();
                if ($session) { $user = User::find($session->user_id); $snapshot = (int) $session->server_upload_rate; break; }
                usleep(100000);
            }
            if (!$user) return response()->json([],404);
        } else {
            $user = AuthTokens::userFromToken((string) $request->input('jwt', ''));
        }
        if (!$user || !$user->active) return response()->json([],401);
        $current = app(ReverseShareFinalization::class)->uploadRate($user);
        $rate = $snapshot > 0 && $current > 0 ? min($snapshot, $current) : max($snapshot, $current);
        return response()->json(['key'=>'user-' . $user->id,'bytes_per_second'=>$rate]);
    }
}
