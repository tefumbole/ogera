<?php

namespace App\Http\Controllers;

use App\GalleryItem;
use App\SiteReview;
use App\SiteSetting;
use App\Support\GalleryEmbed;
use App\Support\Reviews;
use App\Support\RoleAccess;
use App\Support\SiteContent;
use App\Support\SiteMenu;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class SiteContentController extends Controller
{
    /** Site Content is gated by the "site_content" permission (Super Admin always allowed). */
    protected function authorizeAdmin()
    {
        if (! Auth::check() || ! RoleAccess::allows('site_content')) {
            abort(403, 'You are not allowed to manage site content.');
        }
    }

    public function index(Request $request)
    {
        $this->authorizeAdmin();

        $tab = $request->get('tab', 'landing-menu');

        $data = [
            'tab'          => $tab,
            'landing'      => SiteMenu::landingItems(),
            'side'         => SiteMenu::sideItems(),
            'settings'     => SiteMenu::settingsItems(),
            'landingOrder' => SiteMenu::landingOrder(),
            'sideOrder'    => SiteMenu::sideOrder(),
            'settingsOrder' => SiteMenu::settingsOrder(),
            'schema'       => SiteContent::orderedSchema(),
            'pageSchema'   => SiteContent::pageSchema($tab),
            'galleryItems' => $tab === 'gallery' ? GalleryItem::ordered()->get() : collect(),
            'galleryTypes' => GalleryEmbed::types(),
        ];

        if ($tab === 'reviews') {
            $reviews = SiteReview::ordered()->get();
            $data['reviewsPending'] = $reviews->where('is_public', false)->values();
            $data['reviewsPublic'] = $reviews->where('is_public', true)->values();
            $data['reviewsSettings'] = [
                'enabled' => Reviews::isEnabled(),
                'outbound_cta' => Reviews::outboundCtaEnabled(),
                'hold_below' => Reviews::holdBelow(),
                'headline' => SiteContent::text('reviews.headline', 'Client Reviews'),
                'subtext' => SiteContent::text('reviews.subtext', 'Real words from the people we have worked with.'),
                'public_url' => Reviews::publicUrl(),
            ];
        }

        return view('site_content.index', $data);
    }

    public function saveLandingMenu(Request $request)
    {
        $this->authorizeAdmin();
        $this->saveOrder($request, 'landing_menu_order', SiteMenu::landingItems());

        return redirect('/admin/site-content?tab=landing-menu')->with('message', 'Landing menu order saved.');
    }

    public function saveSideMenu(Request $request)
    {
        $this->authorizeAdmin();
        $this->saveOrder($request, 'side_menu_order', SiteMenu::sideItems());

        return redirect('/admin/site-content?tab=side-menu')->with('message', 'Side menu order saved.');
    }

    public function saveSettingsMenu(Request $request)
    {
        $this->authorizeAdmin();
        $this->saveOrder($request, 'settings_menu_order', SiteMenu::settingsItems());

        return redirect('/admin/site-content?tab=settings-menu')->with('message', 'Settings menu order saved.');
    }

    public function saveContentTabs(Request $request)
    {
        $this->authorizeAdmin();
        $this->saveOrder($request, 'content_tabs_order', SiteContent::contentTabItems());

        return redirect('/admin/site-content?tab=content-tabs')->with('message', 'Content tab order saved.');
    }

    public function saveContent(Request $request, $page)
    {
        $this->authorizeAdmin();

        $pageSchema = SiteContent::pageSchema($page);
        if (! $pageSchema) {
            abort(404);
        }

        $content = (array) $request->input('content', []);

        foreach ($pageSchema['fields'] as $key => [$type, $label, $default]) {
            if ($type === 'image') {
                $file = $request->file('image.' . $key);
                if ($file && $file->isValid()) {
                    $dir = public_path('images/site');
                    if (! is_dir($dir)) {
                        @mkdir($dir, 0775, true);
                    }
                    $ext = strtolower($file->getClientOriginalExtension() ?: 'png');
                    $name = 'site_' . $page . '_' . $key . '_' . time() . '.' . $ext;
                    $file->move($dir, $name);
                    SiteContent::put($page . '.' . $key, 'images/site/' . $name);
                }
                // no file uploaded -> keep existing value
                continue;
            }

            if (array_key_exists($key, $content)) {
                SiteContent::put($page . '.' . $key, $content[$key]);
            }
        }

        return redirect('/admin/site-content?tab=' . $page)->with('message', ucfirst($page) . ' content saved.');
    }

    public function storeGalleryItem(Request $request)
    {
        $this->authorizeAdmin();

        $types = array_keys(GalleryEmbed::types());
        $request->validate([
            'type'        => 'required|in:' . implode(',', $types),
            'title'       => 'nullable|string|max:255',
            'description' => 'nullable|string|max:2000',
            'media_url'   => 'nullable|url|max:2048',
            'file'        => 'nullable|file|max:51200',
        ]);

        $type = $request->input('type');
        $filePath = null;

        if (in_array($type, GalleryEmbed::fileTypes(), true)) {
            $file = $request->file('file');
            if (! $file || ! $file->isValid()) {
                return back()->withErrors(['file' => 'Please upload a file for this media type.'])->withInput();
            }
            $filePath = $this->storeGalleryFile($file, $type);
            if ($filePath === null) {
                return back()->withErrors(['file' => 'That file type is not allowed.'])->withInput();
            }
        } elseif (in_array($type, GalleryEmbed::urlTypes(), true)) {
            if (! $request->filled('media_url')) {
                return back()->withErrors(['media_url' => 'Please paste a link for this media type.'])->withInput();
            }
        }

        $maxSort = (int) GalleryItem::max('sort_order');

        GalleryItem::create([
            'type'        => $type,
            'title'       => $request->input('title'),
            'description' => $request->input('description'),
            'file_path'   => $filePath,
            'media_url'   => $request->input('media_url'),
            'sort_order'  => $maxSort + 1,
            'is_published'=> true,
        ]);

        return redirect('/admin/site-content?tab=gallery')->with('message', 'Gallery item added.');
    }

    public function updateGalleryItem(Request $request, $id)
    {
        $this->authorizeAdmin();

        $item = GalleryItem::findOrFail($id);
        $types = array_keys(GalleryEmbed::types());

        $request->validate([
            'type'        => 'required|in:' . implode(',', $types),
            'title'       => 'nullable|string|max:255',
            'description' => 'nullable|string|max:2000',
            'media_url'   => 'nullable|url|max:2048',
            'file'        => 'nullable|file|max:51200',
        ]);

        $type = $request->input('type');
        $filePath = $item->file_path;

        if ($request->hasFile('file') && $request->file('file')->isValid()) {
            $filePath = $this->storeGalleryFile($request->file('file'), $type);
            if ($filePath === null) {
                return back()->withErrors(['file' => 'That file type is not allowed.'])->withInput();
            }
        } elseif (in_array($type, GalleryEmbed::urlTypes(), true)) {
            $filePath = null;
        }

        $item->update([
            'type'        => $type,
            'title'       => $request->input('title'),
            'description' => $request->input('description'),
            'file_path'   => $filePath,
            'media_url'   => $request->input('media_url'),
        ]);

        return redirect('/admin/site-content?tab=gallery')->with('message', 'Gallery item updated.');
    }

    public function deleteGalleryItem($id)
    {
        $this->authorizeAdmin();
        GalleryItem::findOrFail($id)->delete();

        return redirect('/admin/site-content?tab=gallery')->with('message', 'Gallery item removed.');
    }

    public function reorderGalleryItems(Request $request)
    {
        $this->authorizeAdmin();

        $order = array_map('intval', (array) $request->input('order', []));
        foreach ($order as $pos => $id) {
            GalleryItem::where('id', $id)->update(['sort_order' => $pos]);
        }

        return redirect('/admin/site-content?tab=gallery')->with('message', 'Gallery order saved.');
    }

    private function storeGalleryFile($file, $type)
    {
        $dir = public_path('images/gallery');
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $allowed = [
            'image' => ['jpg', 'jpeg', 'png', 'webp', 'gif'],
            'video' => ['mp4', 'webm', 'mov'],
            'audio' => ['mp3', 'm4a', 'wav', 'ogg'],
        ];
        if (! isset($allowed[$type])) {
            return null;
        }
        $original = strtolower((string) $file->getClientOriginalName());
        if (strpos($original, '.php') !== false || strpos($original, '.phtml') !== false || strpos($original, '.phar') !== false) {
            return null;
        }
        $ext = strtolower((string) $file->getClientOriginalExtension());
        if (! in_array($ext, $allowed[$type], true)) {
            return null;
        }
        if ($type === 'image' && ! @getimagesize($file->getRealPath())) {
            return null;
        }
        $name = 'gallery_' . $type . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        $file->move($dir, $name);

        return 'images/gallery/' . $name;
    }

    private function saveOrder(Request $request, $settingKey, array $items)
    {
        $order = (array) $request->input('order', []);
        $valid = array_keys($items);
        $order = array_values(array_filter($order, function ($k) use ($valid) {
            return in_array($k, $valid, true);
        }));
        SiteSetting::setValue($settingKey, $order);
    }
}
