<?php

namespace App\Http\Controllers;

use App\KbArticle;
use App\Misc\BrowserApp;
use App\User;
use Illuminate\Http\Request;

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

    public function index(Request $request)
    {
        $user = auth()->user();

        return view('kb/index', [
            'kb'         => BrowserApp::kbData($user, 'index', null, $request->query()),
            'categories' => self::categories($user),
            'category'   => is_string($request->query('category')) ? $request->query('category') : '',
            'can_manage' => KbArticle::canManage($user),
        ]);
    }

    public function show($id)
    {
        $user = auth()->user();
        $article = KbArticle::visibleTo($user)->findOrFail($id);

        return view('kb/article', [
            'article'    => $article,
            'kb'         => BrowserApp::kbData($user, 'article', $article->id),
            'categories' => self::categories($user),
        ]);
    }

    public function edit(Request $request, $id = null)
    {
        $user = auth()->user();
        $article = $id ? KbArticle::visibleTo($user)->findOrFail($id) : new KbArticle();
        if (!KbArticle::canManage($user) || ($article->exists && !$article->canBeEditedBy($user))) {
            abort(403);
        }

        return view('kb/edit', [
            'article'    => $article,
            'kb'         => BrowserApp::kbData($user, $article->exists ? 'edit' : 'new', $article->id, $request->query()),
            'categories' => self::categories($user),
        ]);
    }

    /**
     * The categories of the articles a user can read, for the list beside the pages.
     */
    protected static function categories(User $user)
    {
        return KbArticle::visibleTo($user)->whereNotNull('category')->distinct()->orderBy('category')->pluck('category');
    }
}
