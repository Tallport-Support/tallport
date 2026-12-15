<?php

namespace App\Http\Controllers;

use App\KbArticle;

/**
 * The knowledge base: articles for agents (Knowledge Base in the menu), written by admins and users
 * allowed to manage it, inserted in replies from the editor. Its pages are drawn in the browser
 * (js/app/kb.js) with KbArticle/*, the categories beside them.
 */
class KnowledgeBaseController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    public function index()
    {
        return view('app');
    }

    public function show($id)
    {
        KbArticle::visibleTo(auth()->user())->findOrFail($id);

        return view('app');
    }

    public function edit($id = null)
    {
        $user = auth()->user();
        $article = $id ? KbArticle::visibleTo($user)->findOrFail($id) : null;
        if (!KbArticle::canManage($user) || ($article && !$article->canBeEditedBy($user))) {
            abort(403);
        }

        return view('app');
    }
}
