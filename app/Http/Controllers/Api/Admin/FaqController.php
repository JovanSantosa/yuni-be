<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\FaqResource;
use App\Models\Faq;
use Illuminate\Http\Request;

class FaqController extends Controller
{
    public function index()
    {
        $faqs = Faq::orderBy('order')->orderBy('id')->get();
        return FaqResource::collection($faqs);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'question' => ['required'],
            'answer' => ['required'],
            'is_active' => ['boolean'],
            'order' => ['integer'],
        ]);

        if (is_array($validated['question'])) {
            $validated['question'] = json_encode($validated['question'], JSON_UNESCAPED_UNICODE);
        }
        if (is_array($validated['answer'])) {
            $validated['answer'] = json_encode($validated['answer'], JSON_UNESCAPED_UNICODE);
        }

        $faq = Faq::create($validated);
        return new FaqResource($faq);
    }

    public function update(Request $request, Faq $faq)
    {
        $validated = $request->validate([
            'question' => ['required'],
            'answer' => ['required'],
            'is_active' => ['boolean'],
            'order' => ['integer'],
        ]);

        if (is_array($validated['question'])) {
            $validated['question'] = json_encode($validated['question'], JSON_UNESCAPED_UNICODE);
        }
        if (is_array($validated['answer'])) {
            $validated['answer'] = json_encode($validated['answer'], JSON_UNESCAPED_UNICODE);
        }

        $faq->update($validated);
        return new FaqResource($faq);
    }

    public function destroy(Faq $faq)
    {
        $faq->delete();
        return response()->json(['message' => __('admin.faq_deleted')]);
    }
}
