<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\SubscriptionPlan;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class PublicPageController extends Controller
{
    public function home(): View
    {
        $meteredPlan = SubscriptionPlan::where('slug', 'metered-billing')->first();
        $starterPlan = SubscriptionPlan::where('slug', 'starter-bonus')->first();

        return view('public.home', [
            'meteredPlan' => $meteredPlan,
            'starterPlan' => $starterPlan,
        ]);
    }

    public function platform(): View
    {
        return view('public.platform');
    }

    public function knowledgeEngine(): View
    {
        return view('public.knowledge-engine');
    }

    public function unifiedInbox(): View
    {
        return view('public.unified-inbox');
    }

    public function businessIntelligence(): View
    {
        return view('public.business-intelligence');
    }

    public function automation(): View
    {
        return view('public.automation');
    }

    public function integrations(): View
    {
        return view('public.integrations');
    }

    public function solutions(): View
    {
        return view('public.solutions');
    }

    public function pricing(): View
    {
        $plans = SubscriptionPlan::where('is_active', true)
            ->orderBy('sort_order', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $meteredPlan = $plans->firstWhere('slug', 'metered-billing') 
            ?? SubscriptionPlan::where('slug', 'metered-billing')->first();
        $starterPlan = $plans->firstWhere('slug', 'starter-bonus') 
            ?? SubscriptionPlan::where('slug', 'starter-bonus')->first();

        return view('public.pricing', [
            'plans'       => $plans,
            'meteredPlan' => $meteredPlan,
            'starterPlan' => $starterPlan,
        ]);
    }

    public function about(): View
    {
        return view('public.about');
    }

    public function contact(): View
    {
        return view('public.contact');
    }

    public function resources(): View
    {
        return view('public.resources');
    }

    public function resourceGuide(string $slug): View
    {
        $slugToKey = [
            'spreadsheet-ingestion-guide' => 'g1',
            'storefront-web-widget-embed' => 'g2',
            'rbac-security-multi-tenancy' => 'g3',
        ];

        abort_unless(isset($slugToKey[$slug]), 404);

        $guideKey = $slugToKey[$slug];
        $guides = collect($slugToKey)->map(function (string $key, string $itemSlug) {
            return [
                'slug'  => $itemSlug,
                'key'   => $key,
                'title' => __("public.resources.{$key}_title"),
                'tag'   => __("public.resources.{$key}_tag"),
            ];
        })->values()->all();

        return view('public.resource-guide', [
            'slug'     => $slug,
            'guideKey' => $guideKey,
            'guide'    => __("public.resources_guides.{$slug}"),
            'guides'   => $guides,
        ]);
    }

    public function faq(): View
    {
        return view('public.faq');
    }

    public function privacy(): View
    {
        return view('public.privacy');
    }

    public function terms(): View
    {
        return view('public.terms');
    }

    public function cookies(): View
    {
        return view('public.cookies');
    }
}
