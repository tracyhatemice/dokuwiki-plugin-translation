<?php

namespace dokuwiki\plugin\translation\test;

use dokuwiki\Extension\Event;
use DokuWikiTest;

/**
 * Security and hardening regression tests for translation plugin
 *
 * @group plugin_translation
 * @group plugins
 */
class SecurityHardeningTest extends DokuWikiTest
{
    protected $pluginsEnabled = ['translation'];

    public function setUp(): void
    {
        parent::setUp();

        global $conf, $MSG, $USERINFO, $INPUT, $AUTH_ACL;
        $conf['lang'] = 'en';
        unset($conf['lang_before_translation']);
        $conf['plugin']['translation']['translations'] = 'de fr';
        $conf['plugin']['translation']['translationns'] = '';
        $conf['plugin']['translation']['copytrans'] = 1;
        $conf['plugin']['translation']['checkage'] = 1;
        $conf['plugin']['translation']['skiptrans'] = '';
        $conf['useacl'] = 1;
        $conf['superuser'] = 'adminuser';
        $conf['manager'] = 'manageruser';
        $conf['hidepages'] = '';

        $AUTH_ACL = [
            "*               @ALL           8\n",
        ];
        $_SERVER['REMOTE_USER'] = 'adminuser';
        $INPUT->server->set('REMOTE_USER', 'adminuser');
        $USERINFO = ['name' => 'Admin', 'mail' => 'admin@example.com', 'grps' => ['admin', 'user']];
        $MSG = [];
    }

    protected function loginAs(string $user, array $groups): void
    {
        global $USERINFO, $INPUT;
        $_SERVER['REMOTE_USER'] = $user;
        $INPUT->server->set('REMOTE_USER', $user);
        $USERINFO = ['name' => $user, 'mail' => "$user@example.com", 'grps' => $groups];
    }

    protected function resetHelperAndAction(): array
    {
        $helper = plugin_load('helper', 'translation');
        $helper->__construct();
        $action = plugin_load('action', 'translation', true);
        return [$helper, $action];
    }

    public function testCopytransRejectsUnknownFromlangAndEscapesMsgOutput(): void
    {
        global $ID, $INPUT, $MSG;

        saveWikiText('xsspage', 'English body', 'init');
        saveWikiText('de:xsspage', 'German body', 'init');
        $ID = 'fr:xsspage';

        [, $action] = $this->resetHelperAndAction();

        // 1. Missing fromlang must not emit Undefined array key warning
        $_REQUEST = [];
        $INPUT = new \dokuwiki\Input\Input();
        $MSG = [];
        $data = ['id' => 'fr:xsspage', 'tpl' => ''];
        $event = new Event('COMMON_PAGETPL_LOAD', $data);
        $action->handlePageTemplates($event);
        $this->assertStringContainsString('English body', $data['tpl']);

        // 2. Malicious fromlang must fall back safely and emit zero raw HTML
        $payload = '"><script>alert(1)</script>';
        $_REQUEST['fromlang'] = $payload;
        $INPUT = new \dokuwiki\Input\Input();
        $INPUT->set('fromlang', $payload);
        $MSG = [];
        $data2 = ['id' => 'fr:xsspage', 'tpl' => ''];
        $event2 = new Event('COMMON_PAGETPL_LOAD', $data2);
        $action->handlePageTemplates($event2);

        $this->assertStringContainsString('English body', $data2['tpl']);
        $allMsgs = implode("\n", array_column($MSG, 'msg'));
        $this->assertStringNotContainsString('<script>', $allMsgs);
    }

    public function testCopytransAndUiRespectReadAclAndHiddenPages(): void
    {
        global $ID, $INFO, $ACT, $AUTH_ACL, $INPUT;

        saveWikiText('secretpage', 'TOP SECRET ENGLISH CONTENT', 'init');
        saveWikiText('de:secretpage', 'TOP SECRET GERMAN CONTENT', 'init');
        // Wait or touch secretpage newer than fr:secretpage for checkage
        saveWikiText('fr:existingpage', 'French copy', 'init');
        @touch(wikiFN('fr:existingpage'), time() - 3600);
        saveWikiText('existingpage', 'SECRET NEWER ENGLISH', 'init');
        @touch(wikiFN('existingpage'), time());

        // User 'translator' has AUTH_CREATE on fr:* only, AUTH_NONE everywhere else
        $AUTH_ACL = [
            "*               @ALL           0\n",
            "fr:*            translator     4\n",
        ];
        $this->loginAs('translator', ['user']);
        [$helper, $action] = $this->resetHelperAndAction();

        // 1. getAvailableTranslations must omit unreadable en & de pages
        $this->assertSame([], $helper->getAvailableTranslations('fr:secretpage'));

        // 2. handlePageTemplates must NOT preload unreadable wikitext via copytrans
        $ID = 'fr:secretpage';
        $_REQUEST = ['fromlang' => 'en'];
        $INPUT = new \dokuwiki\Input\Input();
        $INPUT->set('fromlang', 'en');
        $INPUT->server->set('REMOTE_USER', 'translator');
        $data = ['id' => 'fr:secretpage', 'tpl' => ''];
        $event = new Event('COMMON_PAGETPL_LOAD', $data);
        $action->handlePageTemplates($event);
        $this->assertStringNotContainsString('TOP SECRET', $data['tpl']);

        // 3. showTranslations must not expose wikilink1 for unreadable translations
        $ID = 'fr:existingpage';
        $ACT = 'show';
        $INFO = pageinfo();
        $html = $helper->showTranslations(false);
        $this->assertStringNotContainsString('wikilink1" title="English"', $html);
        $this->assertStringNotContainsString('wikilink1" href="/doku.php?id=existingpage"', $html);

        // 4. checkage must not disclose mtime/diff of unreadable original
        ob_start();
        $helper->checkage();
        $ageHtml = ob_get_clean();
        $this->assertSame('', $ageHtml);

        // 5. addHrefLangAttributes must not emit unreadable alternates
        $meta = ['link' => []];
        $metaEvent = new Event('TPL_METAHEADER_OUTPUT', $meta);
        $action->addHrefLangAttributes($metaEvent);
        $hrefs = array_column($meta['link'], 'href');
        foreach ($hrefs as $href) {
            $this->assertStringNotContainsString('id=existingpage', $href);
        }
    }

    public function testAdminAndRemoteRespectReadAclAndDoNotWarnOnMissingPages(): void
    {
        global $AUTH_ACL, $conf;

        saveWikiText('pubdoc', 'Public doc', 'init');
        saveWikiText('privdoc', 'Private doc', 'init');
        // Manager can read pubdoc (and de:pubdoc) but has AUTH_NONE on privdoc
        $AUTH_ACL = [
            "*               @ALL           0\n",
            "pubdoc          manageruser    1\n",
            "de:pubdoc       manageruser    1\n",
            "fr:pubdoc       manageruser    1\n",
        ];
        $this->loginAs('manageruser', ['user']);
        $this->resetHelperAndAction();

        // Remote API must not warn on missing translations and must exclude unreadable privdoc
        $remote = plugin_load('remote', 'translation', true);
        $outdated = $remote->getOutdated('');

        $origIds = array_map(static fn($r) => $r->originalID, $outdated);
        $this->assertContains('pubdoc', $origIds);
        $this->assertNotContains('privdoc', $origIds);
        foreach ($outdated as $item) {
            if ($item->status === 'missing') {
                $this->assertSame(0, $item->lastModified);
            }
        }

        // Admin HTML must exclude unreadable privdoc and escape language headers
        $admin = plugin_load('admin', 'translation', true);
        ob_start();
        $admin->html();
        $adminHtml = ob_get_clean();
        $this->assertStringContainsString('pubdoc', $adminHtml);
        $this->assertStringNotContainsString('privdoc', $adminHtml);
    }

    public function testGetBrowserLangHandlesMissingHeaderAndEmptyDefaultLanguage(): void
    {
        global $INPUT;
        [$helper, ] = $this->resetHelperAndAction();

        // 1. Missing Accept-Language header must return false without warnings/deprecations
        unset($_SERVER['HTTP_ACCEPT_LANGUAGE']);
        $INPUT = new \dokuwiki\Input\Input();
        $this->assertFalse($helper->getBrowserLang());

        // 2. Empty default language entry in $this->translations must not match empty delimiters
        $_SERVER['HTTP_ACCEPT_LANGUAGE'] = ',,;q=0.5';
        $INPUT = new \dokuwiki\Input\Input();
        $this->assertFalse($helper->getBrowserLang());

        // 3. Valid configured language still matches cleanly
        $_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'fr-FR,fr;q=0.9,en;q=0.8';
        $INPUT = new \dokuwiki\Input\Input();
        $this->assertSame('fr', $helper->getBrowserLang());
    }

    public function testGetAllTranslatablePagesEnforcesNamespaceBoundary(): void
    {
        global $conf;
        $conf['plugin']['translation']['translationns'] = 'docs';
        [$helper, ] = $this->resetHelperAndAction();

        $this->expectException(\RuntimeException::class);
        $helper->getAllTranslatablePages('docs_private');
    }

    public function testIstranslatableHandlesSlashInSkiptrans(): void
    {
        global $conf;
        $conf['plugin']['translation']['skiptrans'] = 'foo/bar';
        [$helper, ] = $this->resetHelperAndAction();

        $this->assertTrue($helper->istranslatable('normal:page', false));
    }

    public function testTranslateUiWorksWithTranslationNsAndTranslateJsUrlEncodes(): void
    {
        global $conf, $INPUT, $ACT;
        $conf['plugin']['translation']['translationns'] = 'docs';
        $conf['plugin']['translation']['translations'] = 'en de';
        $conf['lang'] = 'en';
        unset($conf['lang_before_translation']);
        $ACT = 'admin';

        [, $action] = $this->resetHelperAndAction();

        $_REQUEST = ['lang' => 'de'];
        $INPUT = new \dokuwiki\Input\Input();
        $INPUT->set('lang', 'de');
        $langData = 'en';
        $event = new Event('INIT_LANG_LOAD', $langData);
        $action->translateUI($event);
        $this->assertSame('de', $langData);

        // translateJS must URL-encode (rawurlencode) rather than HTML-encode (&amp;)
        $conf['lang'] = 'a&b';
        $meta = ['script' => [['src' => '/lib/exe/js.php?t=dokuwiki']]];
        $jsEvent = new Event('TPL_METAHEADER_OUTPUT', $meta);
        $action->translateJS($jsEvent);
        $this->assertSame('/lib/exe/js.php?t=dokuwiki&lang=a%26b', $meta['script'][0]['src']);
    }
}
