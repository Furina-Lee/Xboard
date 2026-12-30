<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Http\Resources\KnowledgeResource;
use App\Models\Knowledge;
use App\Models\User;
use App\Services\UserService;
use App\Utils\Helper;
use Illuminate\Http\Request;

class KnowledgeController extends Controller
{
    private UserService $userService;

    public function __construct(UserService $userService)
    {
        $this->userService = $userService;
    }

    public function fetch(Request $request)
    {
        $request->validate([
            'id' => 'nullable|sometimes|integer|min:1',
            'language' => 'nullable|sometimes|string|max:10',
            'keyword' => 'nullable|sometimes|string|max:255',
        ]);

        return $request->input('id')
            ? $this->fetchSingle($request)
            : $this->fetchList($request);
    }

    public function getCategory(Request $request)
    {
        $request->validate(['language' => 'nullable|string|max:10']);
        $categories = $this->buildKnowledgeQuery(['category'])
            ->where('language', $request->input('language') ?: app()->getLocale())
            ->orderBy('sort')->orderBy('id')
            ->pluck('category')->uniqueStrict()->values();

        return $this->success($categories);
    }

    private function fetchSingle(Request $request)
    {
        $knowledge = $this->buildKnowledgeQuery()
            ->where('id', $request->input('id'))
            ->first();

        if (!$knowledge) {
            return $this->fail([404, __('Article does not exist')]);
        }

        $knowledge = $knowledge->toArray();
        $knowledge = $this->processKnowledgeContent($knowledge, $request->user());

        return $this->success(KnowledgeResource::make($knowledge));
    }

    private function fetchList(Request $request)
    {
        $builder = $this->buildKnowledgeQuery(['id', 'category', 'title', 'updated_at', 'body'])
            ->where('language', $request->input('language') ?: app()->getLocale())
            ->orderBy('sort')->orderBy('id');

        $keyword = $request->input('keyword');
        if ($request->filled('keyword')) {
            $builder = $builder->where(function ($query) use ($keyword) {
                $query->where('title', 'LIKE', "%{$keyword}%")
                    ->orWhere('body', 'LIKE', "%{$keyword}%");
            });
        }

        $knowledges = $builder->get()
            ->map(function ($knowledge) use ($request) {
                $knowledge = $knowledge->toArray();
                $knowledge = $this->processKnowledgeContent($knowledge, $request->user());
                return KnowledgeResource::make($knowledge);
            })
            ->groupBy('category');

        return $this->success($knowledges);
    }

    private function buildKnowledgeQuery(array $select = ['*'])
    {
        return Knowledge::select($select)->where('show', 1);
    }

    private function processKnowledgeContent(array $knowledge, User $user): array
    {
        if (!isset($knowledge['body'])) {
            return $knowledge;
        }

        if (!$this->userService->isAvailable($user)) {
            $this->formatAccessData($knowledge['body']);
        }
        $subscribeUrl = Helper::getSubscribeUrl($user['token']);
        $knowledge['body'] = $this->replacePlaceholders($knowledge['body'], $subscribeUrl);

        return $knowledge;
    }

    private function formatAccessData(string &$body): void
    {
        $message = '<div class="v2board-no-access">' . __('You must have a valid subscription to view content in this area') . '</div>';
        $body = preg_replace('/<!--access start-->(.*?)<!--access end-->/s', $message, $body) ?? $message;
    }

    private function replacePlaceholders(string $body, string $subscribeUrl): string
    {
        return strtr($body, [
            '{{siteName}}' => (string) admin_setting('app_name', 'XBoard'),
            '{{subscribeUrl}}' => $subscribeUrl,
            '{{urlEncodeSubscribeUrl}}' => urlencode($subscribeUrl),
            '{{safeBase64SubscribeUrl}}' => rtrim(strtr(base64_encode($subscribeUrl), '+/', '-_'), '='),
        ]);
    }
}
