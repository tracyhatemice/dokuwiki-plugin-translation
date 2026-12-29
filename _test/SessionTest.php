<?php

namespace dokuwiki\plugin\translation\test;

use action_plugin_translation;
use dokuwiki\Debug\SessionDeprecationHandler;
use dokuwiki\Extension\Event;
use dokuwiki\Logger;
use dokuwiki\Session;
use DokuWikiTest;

/**
 * Session management tests for the translation plugin
 *
 * @group plugin_translation
 * @group plugins
 */
class SessionTest extends DokuWikiTest
{
    protected $pluginsEnabled = ['translation'];

    /** @var action_plugin_translation */
    protected $action;

    public function setUp(): void
    {
        parent::setUp();

        global $conf;
        $conf['lang'] = 'en';
        unset($conf['lang_before_translation']);
        $conf['plugin']['translation']['translations'] = 'de fr';
        $conf['plugin']['translation']['translateui'] = 1;

        /** @var \helper_plugin_translation $helper */
        $helper = plugin_load('helper', 'translation');
        $helper->loadTranslationNamespaces();
        $this->action = plugin_load('action', 'translation');

        Session::getInstance()->open();
        $this->action->getSession()->set('lc', null);
        unset($_SESSION[DOKU_COOKIE]['translationlc']);

        @unlink(Logger::getInstance(Logger::LOG_DEPRECATED)->getLogfile());
    }

    public function tearDown(): void
    {
        Session::getInstance()->open();
        $this->action->getSession()->set('lc', null);
        unset($_SESSION[DOKU_COOKIE]['translationlc']);
        parent::tearDown();
    }

    protected function runTranslateUI(string $act, ?string $id = null, ?string $langParam = null): string
    {
        global $ACT, $INPUT, $conf;

        $ACT = $act;
        $INPUT->set('id', $id ?? '');
        if ($langParam !== null) {
            $INPUT->set('lang', $langParam);
        } else {
            $INPUT->remove('lang');
        }

        $lang = $conf['lang'];
        $event = new Event('INIT_LANG_LOAD', $lang);
        $this->action->translateUI($event);

        return $event->data;
    }

    public function testTranslateUIDoesNotTriggerSessionDeprecation(): void
    {
        global $conf;

        $handler = new SessionDeprecationHandler();
        $this->setInaccessibleProperty($handler, 'stored', session_encode());
        @unlink(Logger::getInstance(Logger::LOG_DEPRECATED)->getLogfile());

        $result = $this->runTranslateUI('show', 'de:start');

        $this->callInaccessibleMethod($handler, 'checkDirectChanges', []);

        $this->assertFileDoesNotExist(
            Logger::getInstance(Logger::LOG_DEPRECATED)->getLogfile(),
            'translateUI() must write through dokuwiki\\Session without triggering deprecation logs'
        );
        $this->assertArrayNotHasKey('translationlc', $_SESSION[DOKU_COOKIE] ?? []);
        $this->assertSame('de', $result);
        $this->assertSame('de', $conf['lang']);
        $this->assertSame('de', $this->action->getSession()->get('lc'));
    }

    public function testTranslateUIRemembersLocaleFromSessionForNonIdActions(): void
    {
        global $conf;

        $this->runTranslateUI('show', 'de:start');

        // Subsequent non-ID request (e.g. admin) starts with default language and restores from session
        $conf['lang'] = 'en';
        unset($conf['lang_before_translation']);

        $result = $this->runTranslateUI('admin');

        $this->assertSame('de', $result);
        $this->assertSame('de', $conf['lang']);
    }

    public function testTranslateUIResetsSessionLocaleOnDefaultLanguagePage(): void
    {
        global $conf;

        $this->runTranslateUI('show', 'de:start');
        $this->assertSame('de', $this->action->getSession()->get('lc'));

        $handler = new SessionDeprecationHandler();
        $this->setInaccessibleProperty($handler, 'stored', session_encode());
        @unlink(Logger::getInstance(Logger::LOG_DEPRECATED)->getLogfile());

        $conf['lang'] = 'en';
        unset($conf['lang_before_translation']);

        $result = $this->runTranslateUI('show', 'start');

        $this->callInaccessibleMethod($handler, 'checkDirectChanges', []);

        $this->assertFileDoesNotExist(
            Logger::getInstance(Logger::LOG_DEPRECATED)->getLogfile(),
            'Resetting locale in translateUI() must not trigger deprecation logs'
        );
        $this->assertSame('en', $result);
        $this->assertSame('en', $conf['lang']);
        $this->assertFalse($this->action->getSession()->has('lc'));

        // Follow-up non-ID request stays on default language
        $followUp = $this->runTranslateUI('admin');
        $this->assertSame('en', $followUp);
        $this->assertSame('en', $conf['lang']);
    }

    public function testTranslateUIPrefersExplicitLangParamOverSession(): void
    {
        global $conf;

        $this->action->getSession()->set('lc', 'de');

        $result = $this->runTranslateUI('admin', null, 'fr');

        $this->assertSame('fr', $result);
        $this->assertSame('fr', $conf['lang']);
        $this->assertSame('de', $this->action->getSession()->get('lc'));
    }

    public function testTranslateUIIgnoresInvalidSessionLocale(): void
    {
        global $conf;

        $this->action->getSession()->set('lc', 'zz');

        $result = $this->runTranslateUI('admin');

        $this->assertSame('en', $result);
        $this->assertSame('en', $conf['lang']);
    }

    public function testTranslateUIWorksWhenSessionIsClosed(): void
    {
        if (defined('NOSESSION')) {
            $this->markTestSkipped('NOSESSION is defined, there is no PHP session');
        }

        Session::getInstance()->close();
        @unlink(Logger::getInstance(Logger::LOG_DEPRECATED)->getLogfile());

        $result = $this->runTranslateUI('show', 'de:start');

        $this->assertSame(PHP_SESSION_NONE, session_status());
        $this->assertSame('de', $result);
        $this->assertSame('de', $this->action->getSession()->get('lc'));
        $this->assertFileDoesNotExist(
            Logger::getInstance(Logger::LOG_DEPRECATED)->getLogfile()
        );
    }
}
