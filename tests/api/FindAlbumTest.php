<?php

namespace api;

use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;
use Sql;

require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'autoloader.php';

class FindAlbumTest extends TestCase {
    private $http;
    private $sql;

    public function setUp(): void {
        $this->http = new ApiTestClient(['base_uri' => 'http://' . getenv('DB_HOST') . ':' . getenv('HTTP_PORT') . '/']);
        $this->sql = new Sql();
        $this->sql->executeStatement("INSERT INTO `albums` (`id`, `name`, `description`, `location`, `code`) VALUES ('999', 'sample-album', 'sample album for testing', '', 'search-for-me');");
    }

    public function tearDown(): void {
        $this->http = NULL;
        $this->sql->executeStatement("DELETE FROM `albums` WHERE `albums`.`id` = 999;");
        $this->sql->executeStatement("DELETE FROM `albums_for_users` WHERE `albums_for_users`.`album` = 999;");
        $count = $this->sql->getRow("SELECT MAX(`id`) AS `count` FROM `albums`;")['count'];
        $count++;
        $this->sql->executeStatement("ALTER TABLE `albums` AUTO_INCREMENT = $count;");
        $this->sql->disconnect();
    }

    public function testNoAlbumCode() {
        $response = $this->http->request('GET', 'api/find-album.php');
        $this->assertEquals(400, $response->getStatusCode());
        $this->assertEquals("Album code is required", (string)$response->getBody());
    }

    public function testBlankAlbumCode() {
        $response = $this->http->request('GET', 'api/find-album.php', [
            'query' => [
                'code' => ''
            ]
        ]);
        $this->assertEquals(400, $response->getStatusCode());
        $this->assertEquals("Album code can not be blank", (string)$response->getBody());
    }

    public function testBadAlbumCode() {
        $response = $this->http->request('GET', 'api/find-album.php', [
            'query' => [
                'code' => 'some crazy code'
            ]
        ]);
        $this->assertEquals(400, $response->getStatusCode());
        $this->assertEquals("That code does not match any albums", (string)$response->getBody());
    }

    public function testAlbumCodeWrongCase() {
        $response = $this->http->request('GET', 'api/find-album.php', [
            'query' => [
                'code' => 'SEARCH-FOR-ME'
            ]
        ]);
        $this->assertEquals(400, $response->getStatusCode());
        $this->assertEquals("That code does not match any albums", (string)$response->getBody());
    }

    public function testAlbumCode() {
        $cookieJar = CookieJar::fromArray([
            'hash' => '1d7505e7f434a7713e84ba399e937191'
        ], getenv('DB_HOST'));
        $response = $this->http->request('GET', 'api/find-album.php', [
            'query' => [
                'code' => 'search-for-me',
            ],
            'cookies' => $cookieJar
        ]);
        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals(999, (string)$response->getBody());
        $cookieNames = array_column($cookieJar->toArray(), 'Name');
        $this->assertContains('session', $cookieNames);
        $this->assertNotContains('searched', $cookieNames);
    }

    public function testAlbumCodeAgain() {
        $cookieJar = CookieJar::fromArray([
            'hash' => '1d7505e7f434a7713e84ba399e937191',
            'searched' => json_encode([
                999 => hash('sha256', 'albumsearch-for-me')
            ])
        ], getenv('DB_HOST'));
        $response = $this->http->request('GET', 'api/find-album.php', [
            'query' => [
                'code' => 'search-for-me',
            ],
            'cookies' => $cookieJar
        ]);
        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals(999, (string)$response->getBody());
        $this->assertContains('searched', array_column($cookieJar->toArray(), 'Name'));
    }

    public function testAlbumCodePersistsWithPreferenceConsent() {
        $cookieJar = CookieJar::fromArray([
            'CookiePreferences' => '["preferences"]'
        ], getenv('DB_HOST'));
        $response = $this->http->request('GET', 'api/find-album.php', [
            'query' => [
                'code' => 'search-for-me',
            ],
            'cookies' => $cookieJar
        ]);

        $this->assertEquals(999, (string)$response->getBody());
        $this->assertContains('searched', array_column($cookieJar->toArray(), 'Name'));
        $searchedHeader = implode('; ', $response->getHeader('Set-Cookie'));
        $this->assertStringContainsString('searched=', $searchedHeader);
        $this->assertStringContainsString('path=/', strtolower($searchedHeader));
        $this->assertStringContainsString('HttpOnly', $searchedHeader);
        $this->assertStringContainsString('SameSite=Lax', $searchedHeader);
    }

    public function testAlbumCodeClearsPersistentAccessWhenPreferencesRejected() {
        $cookieJar = CookieJar::fromArray([
            'CookiePreferences' => '[]',
            'searched' => json_encode([
                999 => hash('sha256', 'albumsearch-for-me')
            ])
        ], getenv('DB_HOST'));
        $response = $this->http->request('GET', 'api/find-album.php', [
            'query' => [
                'code' => 'search-for-me',
            ],
            'cookies' => $cookieJar
        ]);

        $this->assertEquals(999, (string)$response->getBody());
        $searchedHeader = implode('; ', $response->getHeader('Set-Cookie'));
        $this->assertStringContainsString('searched=deleted', $searchedHeader);
        $this->assertStringContainsString('Max-Age=0', $searchedHeader);
    }

    public function testExistingSessionAccessPersistsAfterAcceptingPreferences() {
        $cookies = CookieJar::fromArray([], getenv('DB_HOST'));
        $lookup = $this->http->request('GET', 'api/find-album.php', [
            'query' => ['code' => 'search-for-me'],
            'cookies' => $cookies
        ]);
        $this->assertEquals(200, $lookup->getStatusCode());
        $this->assertNotContains('searched', array_column($cookies->toArray(), 'Name'));

        $cookies->setCookie(new \GuzzleHttp\Cookie\SetCookie([
            'Name' => 'CookiePreferences',
            'Value' => '["preferences"]',
            'Domain' => getenv('DB_HOST'),
            'Path' => '/'
        ]));
        $response = $this->http->request('POST', 'api/persist-album-access.php', [
            'cookies' => $cookies,
            'headers' => ['Origin' => 'http://' . getenv('DB_HOST') . ':' . getenv('HTTP_PORT')]
        ]);
        $this->assertEquals(204, $response->getStatusCode());
        $this->assertContains('searched', array_column($cookies->toArray(), 'Name'));
        $persisted = $cookies->getCookieByName('searched');
        $this->assertSame(hash('sha256', 'albumsearch-for-me'), json_decode(urldecode($persisted->getValue()), true)[999]);
    }

    public function testPersistSessionAccessRequiresConsentAndPost() {
        $cookies = CookieJar::fromArray([], getenv('DB_HOST'));
        $this->http->request('GET', 'api/find-album.php', [
            'query' => ['code' => 'search-for-me'], 'cookies' => $cookies
        ]);
        $response = $this->http->request('POST', 'api/persist-album-access.php', [
            'cookies' => $cookies,
            'headers' => ['Origin' => 'http://' . getenv('DB_HOST') . ':' . getenv('HTTP_PORT')],
            'http_errors' => false
        ]);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertNotContains('searched', array_column($cookies->toArray(), 'Name'));
        $response = $this->http->request('GET', 'api/persist-album-access.php', [
            'cookies' => $cookies
        ]);
        $this->assertSame(405, $response->getStatusCode());
    }

    public function testAlbumCodeCantAdd() {
        $response = $this->http->request('GET', 'api/find-album.php', [
            'query' => [
                'code' => 'search-for-me',
                'albumAdd' => 1
            ]
        ]);
        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals(999, (string)$response->getBody());
        //UNABLE TO CHECK COOKIE
        $this->assertEquals(0, $this->sql->getRowCount("SELECT * FROM `albums_for_users` WHERE `albums_for_users`.`album` = 999;"));
    }

    public function testAlbumCodeDoesNotAddLoggedInUserViaGet() {
        $cookieJar = CookieJar::fromArray([
            'hash' => '5510b5e6fffd897c234cafe499f76146'
        ], getenv('DB_HOST'));
        $response = $this->http->request('GET', 'api/find-album.php', [
            'query' => [
                'code' => 'search-for-me',
                'albumAdd' => 1
            ],
            'cookies' => $cookieJar
        ]);
        $this->assertEquals(200, $response->getStatusCode());
        $this->assertEquals(999, (string)$response->getBody());
        $this->assertEquals(0, $this->sql->getRowCount(
            "SELECT * FROM `albums_for_users` WHERE `user` = 3 AND `album` = 999;"
        ));
    }
}

?>
