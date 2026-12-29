<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domains\Orders\Actions\ListOrderMessagesAction;
use App\Domains\Orders\Models\Order;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\ListOrderMessagesRequest;
use App\Http\Resources\Api\V1\Admin\OrderMessageResource;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class OrderMessageController extends Controller
{
    /**
     * The chat between the business and the tayar of one order, newest first with cursor pages; with after_id, only
     * newer messages, oldest first. Reading it changes nothing for them.
     */
    public function __invoke(ListOrderMessagesRequest $request, Order $order, ListOrderMessagesAction $listMessages): AnonymousResourceCollection
    {
        $page = $listMessages->handle($order, $request->afterId(), $request->requestedPerPage());

        return OrderMessageResource::collection($page->messages)->additional(['meta' => $page->meta]);
    }
}
