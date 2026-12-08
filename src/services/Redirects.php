<?php
/**
 *
 * @author    dolphiq & Venveo
 * @copyright Copyright (c) 2017 dolphiq
 * @copyright Copyright (c) 2019 Venveo
 */

namespace venveo\redirect\services;

use Craft;
use craft\base\Element;
use craft\errors\ElementNotFoundException;
use craft\events\ElementEvent;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\helpers\UrlHelper;
use craft\models\Site;
use DateTime;
use Exception;
use Throwable;
use venveo\redirect\elements\Redirect;
use venveo\redirect\models\Settings;
use venveo\redirect\Plugin;
use venveo\redirect\records\Redirect as RedirectRecord;
use yii\base\Component;
use yii\base\ExitException;
use yii\db\Expression;
use yii\db\StaleObjectException;
use yii\web\HttpException;
use yii\web\NotFoundHttpException;

/**
 * Class Redirects service.
 *
 *
 * @property-read \craft\models\Site[] $validSites
 */
class Redirects extends Component
{
    private const DYNAMIC_PATTERN_DELIMITER = '~';

    private static array $elementUrisChanging = [];

    /**
     * Returns a redirect by its ID.
     *
     * @param int $redirectId
     * @param int|null $siteId
     *
     * @return Redirect|null
     */
    public function getRedirectById(int $redirectId, int $siteId = null): ?Redirect
    {
        /** @noinspection PhpIncompatibleReturnTypeInspection */
        return Craft::$app->getElements()->getElementById($redirectId, Redirect::class, $siteId);
    }


    /**
     * Processes a 404 event, checking for redirects
     *
     * @param HttpException $exception
     * @throws StaleObjectException
     * @throws Throwable
     */
    public function handle404(HttpException $exception)
    {
        // Path with query params
        $fullPath = Craft::$app->request->getFullPath();
        $queryString = Craft::$app->request->getQueryStringWithoutPath();
        $searchUri = $fullPath;
        if ($queryString) {
            $searchUri .= '?' . $queryString;
        }

        // Strip site path if it exists
        if ($baseUrl = Craft::$app->getSites()->getCurrentSite()->getBaseUrl()) {
            if ($basePath = parse_url($baseUrl, PHP_URL_PATH)) {
                $sitePath = trim($basePath, '/');
                if (!empty($sitePath) && str_starts_with($searchUri, "{$sitePath}/")) {
                    $searchUri = substr($searchUri, strlen("{$sitePath}/"));
                }
            }
        }

        $matchedRedirects = $this->matchingRedirects($searchUri);
        if (empty($matchedRedirects)) {
            /** @var Settings $settings */
            $settings = Plugin::getInstance()->getSettings();
            if ($settings->catchAllActive) {
                $this->register404();
            }
            return;
        }

        // Make sure we handle static redirects first
        usort($matchedRedirects, static function ($a, $b) {
            if ($a->type === 'static' && $b->type === 'dynamic') {
                return -1;
            }

            if ($a->type === 'dynamic' && $b->type === 'static') {
                return 1;
            }

            return 0;
        });

        try {
            $this->doRedirect($matchedRedirects[0], $searchUri);
        } catch (Exception $e) {
            return;
        }
    }

    /**
     * Register the current request as a 404
     *
     * @throws Throwable
     * @throws StaleObjectException
     */
    public function register404()
    {
        $catchAllService = Plugin::getInstance()->catchAll;
        /** @var Settings $settings */
        $settings = Plugin::getInstance()->getSettings();

        $fullPath = Craft::$app->request->getFullPath();
        $queryString = null;
        if (!$settings->stripQueryParameters) {
            $queryString = Craft::$app->request->getQueryString();
        }

        $catchAllService->registerHitByUri($fullPath, $queryString);
    }

    /**
     * Performs the actual redirect
     *
     * @param Redirect $redirect
     * @param $uri
     * @throws Exception
     */
    public function doRedirect(Redirect $redirect, $uri)
    {
        $destinationUrl = null;

        if ($redirect->type === Redirect::TYPE_STATIC) {
            $processedUrl = $redirect->resolveDestinationUrl();
        } elseif ($redirect->type === Redirect::TYPE_DYNAMIC) {
            $sourceUrl = $this->dynamicRedirectPattern($redirect);
            if ($sourceUrl === null) {
                throw new NotFoundHttpException();
            }
            $destinationUrl = $redirect->resolveDestinationUrl();
            if ($destinationUrl === null) {
                Craft::warning('A matched redirect is missing a destination URL: ' . $redirect->id);
                throw new NotFoundHttpException();
            }
            // Only preg_replace if there are replacements available
            if (preg_match('/\$[1-9]+/', $destinationUrl)) {
                $processedUrl = @preg_replace($sourceUrl, $destinationUrl, $uri, 1);
                if ($processedUrl === null) {
                    $this->logInvalidDynamicPattern($redirect, $sourceUrl);
                    throw new NotFoundHttpException();
                }
            } else {
                $processedUrl = $destinationUrl;
            }
        } else {
            return;
        }
        if ($processedUrl === null) {
            Craft::warning('A matched redirect is missing a destination URL: ' . $redirect->id);
            throw new NotFoundHttpException();
        }

        RedirectRecord::updateAll([
            'hitCount' => new Expression('[[hitCount]] + 1'),
            'hitAt' => Db::prepareDateForDb(new DateTime()),
        ], ['id' => $redirect->id]);

        if ($redirect->destinationSiteId) {
            $redirectUrl = UrlHelper::siteUrl($processedUrl, null, null, $redirect->destinationSiteId);
        } else {
            $redirectUrl = UrlHelper::url($processedUrl);
        }

        Craft::$app->response->redirect($redirectUrl, $redirect->statusCode)->send();

        try {
            Craft::$app->end();
        } catch (ExitException $e) {
            Craft::error($e->getMessage(), __METHOD__);
        }
    }

    /**
     * @return Redirect[]
     */
    private function matchingRedirects(string $uri): array
    {
        $siteId = Craft::$app->getSites()->getCurrentSite()->id;
        $baseQuery = Redirect::find()
            ->siteId($siteId)
            ->status(Redirect::STATUS_LIVE);

        // matchingUri() compares exactly; sourceUrl() would parse the URI as a query param.
        /** @var Redirect[] $staticRedirects */
        $staticRedirects = (clone $baseQuery)
            ->matchingUri($uri)
            ->all();

        /** @var Redirect[] $dynamicRedirects */
        $dynamicRedirects = (clone $baseQuery)
            ->type(Redirect::TYPE_DYNAMIC)
            ->all();

        return array_merge($staticRedirects, array_values(array_filter(
            $dynamicRedirects,
            fn(Redirect $redirect) => $this->dynamicRedirectMatches($redirect, $uri)
        )));
    }

    private function dynamicRedirectMatches(Redirect $redirect, string $uri): bool
    {
        $pattern = $this->dynamicRedirectPattern($redirect);
        if ($pattern === null) {
            return false;
        }

        $result = @preg_match($pattern, $uri);
        if ($result === false) {
            $this->logInvalidDynamicPattern($redirect, $pattern);
            return false;
        }

        return $result === 1;
    }

    private function dynamicRedirectPattern(Redirect $redirect): ?string
    {
        $sourceUrl = $redirect->sourceUrl;
        if (!$sourceUrl) {
            return null;
        }

        $delimiter = self::DYNAMIC_PATTERN_DELIMITER;
        return $delimiter . str_replace($delimiter, '\\' . $delimiter, $sourceUrl) . $delimiter;
    }

    private function logInvalidDynamicPattern(Redirect $redirect, string $pattern): void
    {
        Craft::warning(sprintf(
            'Skipping redirect %s because its dynamic source pattern is invalid: %s',
            $redirect->id ?? '(new)',
            $pattern
        ), __METHOD__);
    }

    /**
     * Create a redirect for when an element URI changes on the site
     *
     * @param ElementEvent $e
     */
    public function handleBeforeElementSaved(ElementEvent $e): void
    {
        $element = $e->element;
        $elementId = $element->id;
        $siteId = $element->siteId;
        if (!isset(static::$elementUrisChanging[$siteId])) {
            static::$elementUrisChanging[$siteId] = [];
        }
        // Grab the current URI from the database and store it
        $oldUri = Craft::$app->elements->getElementById($elementId, null, $siteId)?->uri;
        if ($oldUri) {
            static::$elementUrisChanging[$siteId][$elementId] = $oldUri;
        }
    }

    public function handleAfterElementSaved(ElementEvent $e): void
    {
        /** @var Element $savedElement */
        $savedElement = $e->element;
        if ($savedElement instanceof Redirect) {
            return;
        }
        if ($e->isNew || $savedElement->propagating || ElementHelper::isDraftOrRevision($savedElement)) {
            return;
        }
        $siteId = $savedElement->siteId;
        $elementId = $savedElement->id;
        $oldUri = static::$elementUrisChanging[$siteId][$elementId] ?? null;
        $newUri = $savedElement->uri ?? null;
        // If there were no URI changes, let's bail
        if (!$oldUri || !$newUri || $oldUri === $newUri) {
            return;
        }
        // If there's already a redirect for this, bail
        $exists = Redirect::find()
            ->destinationElementId($elementId)
            ->siteId($siteId)
            ->destinationSiteId($siteId)
            ->sourceUrl($oldUri)->exists();
        if ($exists) {
            unset(static::$elementUrisChanging[$siteId][$elementId]);
            return;
        }

        $redirect = new Redirect();
        $redirect->siteId = $siteId;
        $redirect->createdAutomatically = true;
        $redirect->sourceUrl = $oldUri;
        $redirect->destinationUrl = $newUri;
        $redirect->destinationElementId = $elementId;
        $redirect->destinationSiteId = $siteId;
        $redirect->type = Redirect::TYPE_STATIC;
        $redirect->statusCode = '301';

        try {
            Craft::$app->elements->saveElement($redirect);
            unset(static::$elementUrisChanging[$siteId][$elementId]);
        } catch (ElementNotFoundException $e) {
            // This can't happen in this scenario.
        } catch (\yii\base\Exception $e) {
            Craft::error('Failed to save auto-redirect: ' . $e->getMessage(), __METHOD__);
            Craft::error($e->getTraceAsString(), __METHOD__);
        } catch (Throwable $e) {
            Craft::error('Failed to save auto-redirect: ' . $e->getMessage(), __METHOD__);
            Craft::error($e->getTraceAsString(), __METHOD__);
        }
    }


    /**
     * Returns all sites that the user can create redirects in
     *
     * @return Site[]
     */
    public function getValidSites(): array
    {
        $sites = [];
        foreach (Craft::$app->getSites()->getEditableSites() as $site) {
            if (!Craft::$app->config->general->headlessMode && !$site->hasUrls) {
                continue;
            }
            $sites[] = $site;
        }
        return $sites;
    }
}
