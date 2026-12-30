<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class CkeditorFileUploadController extends Controller
{
    /**
     * What the editor's "upload an image" button may put into the public folder (S1, 30 Dec 2026). It used to accept ANY file from an anonymous caller and keep the client's own file
     * name, so a `.php` file arrived runnable, in a folder the web server serves. Now: a signed-in caller (see routes/web.php), an image by its extension AND by what it really is,
     * and a name made here out of safe characters.
     */
    public const IMAGE_TYPES = [
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'gif' => ['image/gif'],
        'webp' => ['image/webp'],
    ];

    public function index(Request $request)
    {
        //
    }

    public function create()
    {
        return view('editor');
    }

    public function store(Request $request)
    {
        $funcNum = (int) $request->input('CKEditorFuncNum');   // a number: it is written into the script below
        $message = $url = '';

        if ($request->hasFile('upload')) {
            $file = $request->file('upload');
            if ($file->isValid()) {
                $extension = strtolower((string) $file->getClientOriginalExtension());
                $mime = (string) $file->getMimeType();
                $isImage = isset(self::IMAGE_TYPES[$extension])
                    && in_array($mime, self::IMAGE_TYPES[$extension], true)
                    && @getimagesize($file->getPathname()) !== false;

                if (! $isImage) {
                    $message = 'Only image files (jpg, png, gif, webp) can be uploaded here.';
                } else {
                    $base = substr((string) preg_replace('/[^A-Za-z0-9_-]+/', '_', pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)), 0, 60);
                    $filename = rand(1000, 9999) . ($base !== '' ? $base : 'image') . '.' . $extension;
                    $file->move(public_path().'/lms_editor_upload/', $filename);
                    $url = url('lms_editor_upload/'.$filename);
                }
            } else {
                $message = 'An error occurred while uploading the file.';
            }
        } else {
            $message = 'No file uploaded.';
        }

        return '<script>window.parent.CKEDITOR.tools.callFunction('.$funcNum.', '.json_encode($url).', '.json_encode($message).')</script>';
    }
}
