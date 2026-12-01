<?php

namespace App\Http\Controllers;

use App\Models\TenantFaq;
use App\Services\N8nAssistantService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MemberAssistantController extends Controller
{
    public function message(Request $request, N8nAssistantService $assistant)
    {
        $validated = $request->validate([
            'messages' => ['required', 'array', 'min:1', 'max:8'],
            'messages.*.role' => ['required', Rule::in(['user', 'assistant'])],
            'messages.*.content' => ['required', 'string', 'max:2000'],
        ]);

        $lastMessage = $validated['messages'][array_key_last($validated['messages'])];
        if ($lastMessage['role'] !== 'user') {
            throw ValidationException::withMessages([
                'messages' => 'The latest message must come from the member.',
            ]);
        }

        $faqEntries = TenantFaq::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->limit(30)
            ->get(['question', 'answer'])
            ->map(fn (TenantFaq $faq) => [
                'question' => $faq->question,
                'answer' => $faq->answer,
            ])
            ->all();

        return response()->json($assistant->reply($validated['messages'], $faqEntries));
    }
}
