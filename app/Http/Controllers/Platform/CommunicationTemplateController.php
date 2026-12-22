<?php

namespace App\Http\Controllers\Platform;

use App\Domain\Communication\Api\TemplateService;
use App\Domain\Communication\Send\Communicator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * The Messages tab (CONTRACT.md 9, 9a, 9b): the kinds of message, the words of each on each way of sending, a preview, and a test to the person editing.
 * The work is in `App\Domain\Communication\Api\TemplateService`; a problem with the wording comes back as a 422 with the sentence under the field it is about.
 */
class CommunicationTemplateController extends CommunicationBaseController
{
    public function __construct(private readonly TemplateService $templates)
    {
    }

    public function types(Request $request): JsonResponse
    {
        try {
            $module = $request->query('module');
            $q = $request->query('q');

            return $this->success('Message types.', $this->templates->types($this->tenant($request), is_string($module) ? $module : null, is_string($q) ? $q : null));
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function show(Request $request, string $type): JsonResponse
    {
        try {
            return $this->success('Message wording.', $this->templates->show($this->tenant($request), $type));
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function save(Request $request, string $type, string $channel): JsonResponse
    {
        try {
            $channelObject = $this->templates->save($this->tenant($request), $this->actor($request)->userId, $type, $channel, $request->only(['subject', 'body', 'status', 'action_path', 'compliance']));

            return $this->success('Saved.', $channelObject);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function reset(Request $request, string $type, string $channel): JsonResponse
    {
        try {
            $this->templates->reset($this->tenant($request), $type, $channel);

            return $this->success('Back to the standard wording.', ['reset' => true]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function preview(Request $request, string $type, string $channel): JsonResponse
    {
        try {
            return $this->success('Preview.', $this->templates->preview($this->tenant($request), $type, $channel, $request->only(['subject', 'body', 'values', 'compliance'])));
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }

    public function test(Request $request, string $type, string $channel): JsonResponse
    {
        try {
            $result = $this->templates->test(
                $this->tenant($request), $this->actor($request)->userId, $type, $channel, $request->only(['subject', 'body']),
                app()->bound(Communicator::class) ? app(Communicator::class) : new Communicator(),
            );

            return $this->success($result['sentence'], ['result' => $result]);
        } catch (Throwable $e) {
            return $this->handle($e);
        }
    }
}
