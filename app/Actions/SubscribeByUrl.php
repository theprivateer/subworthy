<?php

namespace App\Actions;

use App\Reader\GuzzleClient;
use App\Reader\OutboundUrlGuard;
use Laminas\Feed\Reader\Reader;

/**
 * Subscribes a reader to the feed at a URL, or to the one feed a web page advertises. The website's subscribe form
 * and the MCP server's subscribe tool both come through here.
 */
class SubscribeByUrl
{
    public function __construct(private SubscribeToFeed $subscribeToFeed) {}

    public function __invoke(int $userId, string $url): SubscriptionResult
    {
        // The client enforces this too, on every redirect hop. Checking here as well turns
        // what would otherwise surface as a fetch failure into a clear validation message.
        if (! OutboundUrlGuard::isFetchable($url)) {
            return SubscriptionResult::refused(
                'That URL could not be subscribed to. Enter a public http:// or https:// feed address.'
            );
        }

        Reader::setHttpClient(new GuzzleClient);

        try {
            Reader::import($url);
        } catch (\Exception) {
            try {
                $feedLinks = $this->feedLinks($url);
            } catch (\Exception $e) {
                return SubscriptionResult::refused($this->describe($e, $url));
            }

            if (count($feedLinks) !== 1) {
                return SubscriptionResult::choose($feedLinks);
            }

            // This href comes from the markup of the page the user pointed us at, so
            // it is third-party input in its own right and gets the same check.
            $url = $feedLinks[0]['href'];

            if (! OutboundUrlGuard::isFetchable($url)) {
                return SubscriptionResult::refused('The feed advertised by that page could not be subscribed to.');
            }
        }

        return SubscriptionResult::subscribed(($this->subscribeToFeed)($userId, $url));
    }

    /**
     * @return list<array{href: string, title: ?string}>
     */
    private function feedLinks(string $url): array
    {
        $links = [];

        foreach (Reader::findFeedLinks($url) as $link) {
            $links[] = ['href' => (string) $link['href'], 'title' => isset($link['title']) ? (string) $link['title'] : null];
        }

        return $links;
    }

    private function describe(\Exception $e, string $url): string
    {
        $error = $e->getMessage();

        if (str_contains($error, '403 Forbidden')) {
            $error = 'Subscribing to '.$url.' resulted in a \'403 Forbidden\' response';
        } else {
            $error = trim(trim(strip_tags($error)), ':');
        }

        return $error.'.  Contact support@subworthy.com for further assistance.';
    }
}
