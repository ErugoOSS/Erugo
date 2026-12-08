<?php

namespace App\Http\Controllers\Concerns;

use App\Models\File;
use App\Models\Share;
use App\Services\ShareDownloads;
use App\Support\DownloadResume;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;

/**
 * The part of a share download that the web and app controllers have in
 * common: picking the files, counting the download and sending it. Each
 * controller does its own access checks first and words its own errors.
 *
 * The controller using this needs a createDownloadRecord(Share) method.
 */
trait SendsShareFiles
{
    /**
     * The files a request asks for, from its "files" parameter: file ids as
     * an array or separated by commas. Without the parameter, every file in
     * the share. Ids that aren't in the share are left out, so the result is
     * empty when none of them are.
     *
     * @return Collection<int, File>
     */
    protected function requestedShareFiles(Request $request, Share $share): Collection
    {
        $wanted = $request->input('files');
        if ($wanted === null || $wanted === '' || $wanted === []) {
            return $share->files;
        }

        if (!is_array($wanted)) {
            $wanted = explode(',', (string) $wanted);
        }
        $ids = [];
        foreach ($wanted as $id) {
            if (is_scalar($id) && ctype_digit(trim((string) $id))) {
                $ids[(int) $id] = true;
            }
        }

        return $share->files->filter(fn (File $file) => isset($ids[$file->id]))->values();
    }

    /**
     * Send these files of a share: one file as itself, several as a zip.
     *
     * Counts one download, unless the request carries on a download that was
     * already counted (see DownloadResume). Returns the response, or
     * 'missing' if the files aren't on disk, or 'limit' if the share has no
     * downloads left.
     *
     * @param Collection<int, File> $files
     */
    protected function sendShareFiles(Request $request, Share $share, Collection $files): Response|string
    {
        $plan = app(ShareDownloads::class)->plan($share, $files);
        if ($plan === null) {
            return 'missing';
        }

        $metadataEtag = '"' . hash('sha256', $plan['key']) . '"';
        // Metadata-only requests must not consume a share's download quota.
        if ($request->isMethod('HEAD')) {
            $etag = DownloadResume::resumedEtag($request, $share, $plan['key']) ?? $metadataEtag;
            $response = $plan['respond']($request, $etag);
            $response->prepare($request);
            return new Response('', $response->getStatusCode(), $response->headers->all());
        }

        $etag = DownloadResume::resumedEtag($request, $share, $plan['key']);
        if ($etag === null) {
            $download = $this->createDownloadRecord($share);
            if (!$download) {
                return 'limit';
            }
            $etag = DownloadResume::etag($share, $plan['key'], $download->id);
            // A HEAD validator proves content identity, not a counted download.
            // Honor its range only after obtaining a new counted ticket.
            if ($request->headers->get('If-Range') === $metadataEtag) {
                $request->headers->set('If-Range', $etag);
            }
        }

        return $plan['respond']($request, $etag);
    }
}
