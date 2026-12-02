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

        return true;
    }

    /**
     * Return the permalink for a Site
     *
     * @param \QUI\Projects\Site $Site
     *
     * @throws \QUI\Exception
     * @return string
     */
    public static function getPermalinkForSite($Site)
    {
        $Project = $Site->getProject();
        $table   = QUI::getDBProjectTableName('permalinks', $Project, false);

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

        return (int)$Connection->executeStatement($sql, ['lang' => $Project->getLang()]);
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

        self::resolveNotFound(QUI::getRewrite(), $path);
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
                // redirect to original site
                $Redirect = new RedirectResponse($Site->getUrlRewritten());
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
     * @param \QUI\Projects\Site\Edit $Site
     * @param string $url
     */
    public static function onUrlRewritten($Site, string &$url): void
    {
        // try getting the permalink for siteId
        try {
            $permalinkForSite = self::getPermalinkForSite($Site);
            $url = $permalinkForSite;
        } catch (\Exception $Exception) {
//            QUI\System\Log::writeException($Exception);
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
