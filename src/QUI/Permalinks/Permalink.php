<?php

/**
 * This file contains \QUI\Permalinks\Permalink
 */

namespace QUI\Permalinks;

use Doctrine\DBAL\Exception as DBALException;
use QUI;
use QUI\Utils\Doctrine;
use QUI\Utils\Security\Orthos;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Permalink class
 *
 * @author www.pcsg.de (Henning Leutz)
 * @author Jan Wennrich (PCSG)
 */
class Permalink
{
    /**
     * Longest permalink that fits the portable link column (string, length 255).
     */
    public const MAX_LENGTH = 255;

    private static bool $databaseErrorLogged = false;

    /**
     * Permalinks of the current request, key: project_lang_id, value: link or null (none)
     *
     * @var array<string, string|null>
     */
    private static array $linkCache = [];

    /**
     * True while the URL of the site itself is built, the permalink must not replace it
     */
    private static bool $bypassUrlRewritten = false;

    /**
     * Set the permalink for a Site
     *
     * @param \QUI\Projects\Site $Site
     * @param string $permalink
     *
     * @return boolean
     *
     * @throws \QUI\Exception
     */
    public static function setPermalinkForSite($Site, $permalink)
    {
        if ($Site->getId() === 1) {
            throw new QUI\Exception(
                QUI::getLocale()->get(
                    'quiqqer/permalinks',
                    'exception.firstChild.cant.have.permalink'
                )
            );
        }

        self::checkLength((string)$permalink);

        $Project = $Site->getproject();
        $table   = QUI::getDBProjectTableName('permalinks', $Project, false);

        $hasPermalink    = false;
        $permalinkExists = false;

        // has the site a permalink?
        try {
            self::getPermalinkForSite($Site);
            $hasPermalink = true;
        } catch (QUI\Exception $Exception) {
        }

        if ($hasPermalink) {
            throw new QUI\Exception(
                QUI::getLocale()->get(
                    'quiqqer/permalinks',
                    'exception.couldNotSet.site.has.permalink'
                ),
                409
            );
        }

        // does the permalink exist?
        try {
            self::getSiteByPermalink($Project, $permalink);
            $permalinkExists = true;
        } catch (QUI\Exception $Exception) {
            // permalink does not exist, everything is ok
        }

        if ($permalinkExists) {
            throw new QUI\Exception(
                QUI::getLocale()->get(
                    'quiqqer/permalinks',
                    'exception.couldNotSet.already.exists'
                ),
                409
            );
        }

        // @TODO permalink prüfen ob dieser verwendet werden darf

        QUI::getDataBaseConnection()->insert($table, [
            'id'   => $Site->getId(),
            'lang' => $Project->getLang(),
            'link' => $permalink
        ]);

        self::clearCache();

        return true;
    }

    /**
     * Return the permalink for a Site
     *
     * @param \QUI\Projects\Site $Site
     *
     * @throws \QUI\Exception
     * @throws DBALException - e.g. if the permalink table is missing
     * @return string
     */
    public static function getPermalinkForSite($Site)
    {
        $Project  = $Site->getProject();
        $cacheKey = self::getCacheKey($Site);

        if (array_key_exists($cacheKey, self::$linkCache)) {
            if (self::$linkCache[$cacheKey] === null) {
                throw new QUI\Exception(
                    QUI::getLocale()->get(
                        'quiqqer/permalinks',
                        'exception.not.found'
                    ),
                    404
                );
            }

            return self::$linkCache[$cacheKey];
        }

        $table = QUI::getDBProjectTableName('permalinks', $Project, false);

        $QueryBuilder = QUI::getQueryBuilder();
        $result = $QueryBuilder
            ->select(Doctrine::quoteIdentifier('link'))
            ->from(Doctrine::quoteIdentifier($table))
            ->where($QueryBuilder->expr()->eq(Doctrine::quoteIdentifier('id'), ':siteId'))
            ->andWhere($QueryBuilder->expr()->eq(Doctrine::quoteIdentifier('lang'), ':language'))
            ->setParameter('siteId', $Site->getId())
            ->setParameter('language', $Project->getLang())
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();

        self::$linkCache[$cacheKey] = $result === false ? null : (string)$result['link'];

        if ($result === false) {
            throw new QUI\Exception(
                QUI::getLocale()->get(
                    'quiqqer/permalinks',
                    'exception.not.found'
                ),
                404
            );
        }

        return $result['link'];
    }

    /**
     * Return the public URL of a permalink, built like the core builds site URLs
     * (Output::getSiteUrl()): installation directory, language path of the vhost and
     * the host if the site belongs to another project or host than the current request.
     */
    public static function getPermalinkUrl(QUI\Interfaces\Projects\Site $Site, string $link): string
    {
        $Project = $Site->getProject();
        $languagePath = trim($Project->getVHostPath(), '/');
        $url = ltrim($link, '/');

        if ($languagePath !== '') {
            $url = $languagePath . '/' . $url;
        }

        $url = URL_DIR . $url;

        $RewriteProject = QUI::getRewrite()->getProject();

        if ($RewriteProject === null || $RewriteProject->toArray() != $Project->toArray()) {
            return rtrim((string)$Project->getVHost(true, true), '/') . $url;
        }

        $projectHost = str_replace(['https://', 'http://'], '', (string)$Project->getHost());
        $httpHost = $_SERVER['HTTP_HOST'] ?? null;

        if ($httpHost === null || ($httpHost != $projectHost && $projectHost != '')) {
            return rtrim((string)$Project->getVHost(true, true), '/') . $url;
        }

        return $url;
    }

    /**
     * Return the regular URL of a site, without its permalink
     */
    public static function getSiteUrlWithoutPermalink(QUI\Interfaces\Projects\Site $Site): string
    {
        self::$bypassUrlRewritten = true;

        try {
            return $Site->getUrlRewritten();
        } finally {
            self::$bypassUrlRewritten = false;
        }
    }

    /**
     * Forget the cached permalinks, e.g. after a permalink changed
     */
    public static function clearCache(): void
    {
        self::$linkCache = [];
    }

    private static function getCacheKey(QUI\Interfaces\Projects\Site $Site): string
    {
        $Project = $Site->getProject();

        return $Project->getName() . '_' . $Project->getLang() . '_' . (int)$Site->getId();
    }

    /**
     * Return the Site for a specific permalink
     *
     * @param \QUI\Projects\Project $Project
     * @param string $url
     *
     * @throws \QUI\Exception
     * @return \QUI\Projects\Site
     */
    public static function getSiteByPermalink(QUI\Projects\Project $Project, $url)
    {
        $table = QUI::getDBProjectTableName('permalinks', $Project, false);

        $QueryBuilder = QUI::getQueryBuilder();
        $result = $QueryBuilder
            ->select(
                Doctrine::quoteIdentifier('id'),
                Doctrine::quoteIdentifier('lang')
            )
            ->from(Doctrine::quoteIdentifier($table))
            ->where($QueryBuilder->expr()->eq(Doctrine::quoteIdentifier('link'), ':link'))
            ->setParameter('link', $url)
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchAssociative();

        if ($result === false) {
            $params = explode(QUI\Rewrite::URL_PARAM_SEPARATOR, $url);
            $url    = $params[0] . QUI\Rewrite::getDefaultSuffix();

            $QueryBuilder = QUI::getQueryBuilder();
            $result = $QueryBuilder
                ->select(
                    Doctrine::quoteIdentifier('id'),
                    Doctrine::quoteIdentifier('lang')
                )
                ->from(Doctrine::quoteIdentifier($table))
                ->where($QueryBuilder->expr()->eq(Doctrine::quoteIdentifier('link'), ':link'))
                ->setParameter('link', $url)
                ->setMaxResults(1)
                ->executeQuery()
                ->fetchAssociative();

            if ($result !== false) {
                $PermalinkProject = QUI::getProjectManager()->getProject(
                    $Project->getName(),
                    $result['lang']
                );

                return $PermalinkProject->get($result['id']);
            }

            throw new QUI\Exception(
                QUI::getLocale()->get('quiqqer/core', 'exception.site.not.found'),
                404
            );
        }

        $PermalinkProject = \QUI::getProjectManager()->getProject(
            $Project->getName(),
            $result['lang']
        );

        return $PermalinkProject->get($result['id']);
    }

    /**
     * Delete the permalink for a site
     *
     * @param \QUI\Projects\Site $Site
     *
     * @throws \QUI\Exception
     */
    public static function deletePermalinkForSite($Site): void
    {
        $Project = $Site->getProject();
        $table   = QUI::getDBProjectTableName('permalinks', $Project, false);

        QUI::getDataBaseConnection()->delete($table, [
            'id'   => $Site->getId(),
            'lang' => $Project->getLang()
        ]);

        self::clearCache();
    }

    /**
     * Change the permalink of a site that already has one
     *
     * @param \QUI\Projects\Site $Site
     * @param string $permalink
     *
     * @throws \QUI\Exception - 409 if another site already uses the permalink
     */
    public static function changePermalinkForSite($Site, $permalink): void
    {
        self::checkLength((string)$permalink);

        $Project = $Site->getProject();

        try {
            $Owner = self::getSiteByPermalink($Project, $permalink);
        } catch (QUI\Exception) {
            $Owner = null;
        }

        if ($Owner !== null && (int)$Owner->getId() !== (int)$Site->getId()) {
            throw new QUI\Exception(
                QUI::getLocale()->get(
                    'quiqqer/permalinks',
                    'exception.couldNotSet.already.exists'
                ),
                409
            );
        }

        QUI::getDataBaseConnection()->update(
            QUI::getDBProjectTableName('permalinks', $Project, false),
            ['link' => $permalink],
            [
                'id'   => $Site->getId(),
                'lang' => $Project->getLang()
            ]
        );

        self::clearCache();
    }

    /**
     * Remove the permalinks of one project language whose site no longer exists
     *
     * @return int number of removed permalinks
     *
     * @throws DBALException
     */
    public static function removeOrphans(QUI\Projects\Project $Project): int
    {
        $permalinks = QUI::getDBProjectTableName('permalinks', $Project, false);
        $sites = QUI::getDBProjectTableName('sites', $Project);

        $Connection = QUI::getDataBaseConnection();

        if (!$Connection->createSchemaManager()->tablesExist([$permalinks, $sites])) {
            return 0;
        }

        $sql = 'DELETE FROM ' . Doctrine::quoteIdentifier($permalinks)
            . ' WHERE ' . Doctrine::quoteIdentifier('lang') . ' = :lang'
            . ' AND ' . Doctrine::quoteIdentifier('id') . ' NOT IN ('
            . 'SELECT ' . Doctrine::quoteIdentifier('id') . ' FROM ' . Doctrine::quoteIdentifier($sites)
            . ')';

        $removed = (int)$Connection->executeStatement($sql, ['lang' => $Project->getLang()]);

        self::clearCache();

        return $removed;
    }

    /**
     * Setup: remove the permalinks of destroyed sites in every project language
     */
    public static function removeAllOrphans(): void
    {
        foreach (QUI::getProjectManager()::getProjectList() as $Project) {
            try {
                $removed = self::removeOrphans($Project);
            } catch (\Exception $Exception) {
                QUI\System\Log::writeException($Exception);
                continue;
            }

            if ($removed > 0) {
                QUI\System\Log::addInfo(
                    'quiqqer/permalinks: removed ' . $removed . ' permalinks of destroyed sites in '
                    . $Project->getName() . ' (' . $Project->getLang() . ')'
                );
            }
        }
    }

    /**
     * @throws QUI\Exception - 400 if the permalink does not fit the link column
     */
    private static function checkLength(string $permalink): void
    {
        if (mb_strlen($permalink) <= self::MAX_LENGTH) {
            return;
        }

        throw new QUI\Exception(
            QUI::getLocale()->get(
                'quiqqer/permalinks',
                'exception.too.long',
                ['max' => self::MAX_LENGTH]
            ),
            400
        );
    }

    /**
     * Events
     */

    /**
     * Event : on site save
     *
     * @param \QUI\Projects\Site\Edit $Site
     */
    public static function onSiteSaveBefore($Site): void
    {
        $permalink = $Site->getAttribute('quiqqer.permalinks.site.permalink');
        $permalink = self::clearPermaLinkUrl($permalink, $Site->getProject());

        $Site->setAttribute('quiqqer.permalinks.site.permalink', $permalink);
    }

    /**
     * Event : on site save
     *
     * @param \QUI\Projects\Site\Edit $Site
     */
    public static function onSave($Site): void
    {
        if (!$Site->getAttribute('quiqqer.permalinks.site.permalink')) {
            return;
        }

        $permalink = $Site->getAttribute('quiqqer.permalinks.site.permalink');
        $permalink = self::clearPermaLinkUrl($permalink, $Site->getProject());

        try {
            $oldLink = self::getPermalinkForSite($Site);
        } catch (QUI\Exception) {
            $oldLink = null;
        }

        if ($oldLink === $permalink) {
            return;
        }

        try {
            if ($oldLink === null) {
                self::setPermalinkForSite($Site, $permalink);
            } else {
                self::changePermalinkForSite($Site, $permalink);
            }
        } catch (QUI\Exception $Exception) {
            QUI\System\Log::writeException($Exception, QUI\System\Log::LEVEL_INFO);
            QUI::getMessagesHandler()->addError($Exception->getMessage());
        }
    }

    /**
     * Clean a URL -> makes it beautiful
     * unwanted signs will be converted or filtered
     *
     * @param string $url
     * @param QUI\Projects\Project|null $Project - optional, Project clear extension
     *
     * @return string
     */
    public static function clearPermaLinkUrl($url, ?QUI\Projects\Project $Project = null)
    {
        // space separator
        $url = str_replace(QUI\Rewrite::URL_SPACE_CHARACTER, ' ', $url);

        // clear
        $signs = [
//            '-',
            '.',            // put in 17.11.2020
            ',',
            ':',
            ';',
            '#',
            '`',
            '!',
            '§',
            '$',
            '%',
            '&',
            '?',
            '<',
            '>',
            '=',
            '\'',
            '"',
            '@',
            '_',            // put in 17.11.2020
            ']',
            '[',
            '+',
//            '/'            // put in 17.11.2020
        ];

        $url = str_replace($signs, '', $url);
        //$url = preg_replace('[-.,:;#`!§$%&/?<>\=\'\"\@\_\]\[\+]', '', $url);

        // doppelte leerzeichen löschen
        $url = preg_replace('/([ ]){2,}/', "$1", $url);

        // URL Filter
        if ($Project !== null) {
            $name   = $Project->getName();
            $filter = USR_DIR . 'lib/' . $name . '/url.filter.php';
            $func   = 'url_filter_' . $name;

            $filter = realpath($filter);

            if ($filter !== false) {
                $filter = Orthos::clearPath($filter);

                if (is_string($filter) && file_exists($filter)) {
                    require_once $filter;

                    if (function_exists($func)) {
                        $url = $func($url);
                    }
                }
            }
        }

        $url = str_replace(' ', QUI\Rewrite::URL_SPACE_CHARACTER, $url);
//        QUI\System\Log::writeRecursive(['calculated Permalink is:' => $url]);

        return $url;
    }

    /**
     * Event : on site load
     *
     * @param \QUI\Projects\Site\Edit $Site
     */
    public static function onSiteLoad($Site): void
    {
        // if permalink exists, set the meta canonical
        try {
            $link = self::getPermalinkForSite($Site);

            if (empty($link)) {
                return;
            }

            // for the admin
            $Site->setAttribute('quiqqer.permalinks.site.permalink', $link);

            // canonical setzen
            $Site->setAttribute('canonical', $link);
        } catch (QUI\Exception) {
        } catch (DBALException $Exception) {
            // e.g. the permalink table is missing: the site itself must still load
            self::logDatabaseError($Exception);
        }
    }

    /**
     * Event : on error header show before
     * The core found no site for the request. If the path is a permalink, its site is
     * delivered instead of the error site (core: Rewrite::showErrorHeader()).
     */
    public static function onErrorHeaderShowBefore(int $code, string $url = ''): void
    {
        if ($code !== Response::HTTP_NOT_FOUND) {
            return;
        }

        $path = ltrim((string)($_REQUEST['_url'] ?? ''), '/');
        $Rewrite = QUI::getRewrite();
        $Project = $Rewrite->getProject();

        // the permalink URL carries the language path of the vhost, the stored link does not
        if ($Project !== null) {
            $languagePath = trim($Project->getVHostPath(), '/');

            if ($languagePath !== '' && str_starts_with($path, $languagePath . '/')) {
                $path = substr($path, strlen($languagePath) + 1);
            }
        }

        self::resolveNotFound($Rewrite, $path);
    }

    /**
     * Resolve a path the core could not resolve: sets the permalink site at the rewrite
     *
     * @return bool true if a permalink site was set
     */
    public static function resolveNotFound(QUI\Rewrite $Rewrite, string $url): bool
    {
        // media files are irrelevant
        if ($url === '' || str_contains($url, 'media/cache')) {
            return false;
        }

        try {
            $Project = $Rewrite->getProject();

            if ($Project === null) {
                return false;
            }

            $Site = self::getSiteByPermalink($Project, $url);

            if (
                str_contains($url, '.html')
                && (int)QUI::conf('globals', 'htmlSuffix') === 0
            ) {
                // redirect to original site, not to the permalink: it can be the requested URL
                $Redirect = new RedirectResponse(self::getSiteUrlWithoutPermalink($Site));
                $Redirect->setStatusCode(Response::HTTP_SEE_OTHER);

                echo $Redirect->getContent();
                $Redirect->send();
                exit;
            }

            $Rewrite->setSite($Site);

            return true;
        } catch (QUI\Exception $Exception) {
            if ($Exception->getCode() === 705) {
                QUI\System\Log::writeException($Exception, QUI\System\Log::LEVEL_INFO);
            } elseif ($Exception->getCode() === 404) {
                QUI\System\Log::writeDebugException($Exception);
            } else {
                QUI\System\Log::writeException($Exception);
            }
        } catch (DBALException $Exception) {
            self::logDatabaseError($Exception);
        }

        return false;
    }

    /**
     * @deprecated Permalinks are resolved in onErrorHeaderShowBefore, only for requests
     *             the core cannot resolve. Kept for callers of the former event handler.
     */
    public static function onRequest(QUI\Rewrite $Rewrite, string $url): void
    {
        self::resolveNotFound($Rewrite, $url);
    }

    /**
     * Event : on site get url rewritten
     * A site with a permalink is linked by its permalink (navigation, sitemap, canonical, ...).
     * URLs with path or GET parameters (e.g. pagination) keep the regular URL, a permalink
     * only addresses the site itself.
     *
     * @param \QUI\Projects\Site $Site
     * @param mixed $result - URL of a previous handler, false if none
     * @param array<array-key, mixed> $params
     * @param array<array-key, mixed> $getParams
     */
    public static function onSiteGetUrlRewritten(
        $Site,
        mixed &$result,
        array $params = [],
        array $getParams = []
    ): void {
        if (self::$bypassUrlRewritten || !empty($result) || !empty($params) || !empty($getParams)) {
            return;
        }

        try {
            $link = self::getPermalinkForSite($Site);
        } catch (QUI\Exception) {
            return;
        } catch (DBALException $Exception) {
            self::logDatabaseError($Exception);

            return;
        }

        if ($link === '') {
            return;
        }

        $result = self::getPermalinkUrl($Site, $link);
    }

    /**
     * @deprecated The core fires siteGetUrlRewritten, use onSiteGetUrlRewritten
     *
     * @param \QUI\Projects\Site\Edit $Site
     * @param string $url
     */
    public static function onUrlRewritten($Site, string &$url): void
    {
        try {
            $url = self::getPermalinkForSite($Site);
        } catch (\Exception) {
        }
    }

    /**
     * Event : on site destroy
     * The core removes the site data of the site tables only, the permalink table has
     * no language suffix and stays untouched, so the permalink is removed here.
     *
     * @param \QUI\Projects\Site\Edit $Site
     */
    public static function onSiteDestroy($Site): void
    {
        try {
            self::deletePermalinkForSite($Site);
        } catch (\Exception $Exception) {
            QUI\System\Log::writeException($Exception);
        }
    }

    /**
     * Logs a database error once per request, the events run for every site and url.
     */
    private static function logDatabaseError(DBALException $Exception): void
    {
        if (self::$databaseErrorLogged) {
            return;
        }

        self::$databaseErrorLogged = true;
        QUI\System\Log::writeException($Exception);
    }
}
