<?php
namespace App\Http\Middleware;
use App\Services\LocalUploadLock;
use App\Services\PublicationJournal;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class SerializeUploadFinalization
{
    public function handle(Request $request, Closure $next)
    {
        $user = Auth::user();
        if (!$user) return $next($request);
        $lock = LocalUploadLock::acquire('user:' . $user->id);
        if (!$lock) return response()->json(['status'=>'error','code'=>'UPLOAD_FINALIZATION_BUSY','message'=>'Another upload is being finalized. Try again.'], 409, ['Retry-After'=>'2']);
        $uploads = [];
        try {
            // Restore an interrupted publication before allowing another
            // request to consume the same completed upload IDs.
            if (PublicationJournal::protectsUser($user->id)) {
                app(PublicationJournal::class)->recoverUser($user->id);
                if (PublicationJournal::protectsUser($user->id)) return response()->json(['status'=>'error','code'=>'UPLOAD_FINALIZATION_BUSY','message'=>'Previous publication is recovering. Try again.'],409,['Retry-After'=>'2']);
            }
            $ids = $request->input('uploadIds', $request->input('upload_ids', []));
            if (is_array($ids)) {
                $ids = array_values(array_unique(array_filter($ids, fn ($id) => is_string($id) && preg_match('/^[a-zA-Z0-9-]{1,128}$/D', $id))));
                sort($ids, SORT_STRING);
                foreach ($ids as $id) {
                    $upload = LocalUploadLock::acquire('upload:' . $id);
                    if (!$upload) return response()->json(['status'=>'error','code'=>'UPLOAD_FINALIZATION_BUSY','message'=>'Upload is still being transferred. Try again.'],409,['Retry-After'=>'2']);
                    $uploads[] = $upload;
                }
            }
            return $next($request);
        } finally {
            foreach ($uploads as $upload) LocalUploadLock::release($upload);
            LocalUploadLock::release($lock);
        }
    }
}
