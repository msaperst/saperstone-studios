<?php

namespace api;

use CustomAsserts;
use Exception;
use Google\Exception as ExceptionAlias;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\GuzzleException;
use PHPUnit\Framework\TestCase;
use Sql;
use ZipArchive;

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'CustomAsserts.php';
require_once dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'autoloader.php';

class DownloadSelectedImagesTest extends TestCase {
    /**
     * @var Client
     */
    private $http;
    /**
     * @var Sql
     */
    private $sql;
    /**
     * @var string[]
     */
    private $files = array("file.0.png", "file.1.png", "file.2.png", "file.3.png", "file.4.png");

    /**
     * @throws Exception
     */
    public function setUp(): void {
        $this->http = new ApiTestClient(['base_uri' => 'http://' . getenv('DB_HOST') . ':' . getenv('HTTP_PORT') . '/']);
        $this->sql = new Sql();
        $this->sql->executeStatement("INSERT INTO `albums` (`id`, `name`, `description`, `location`) VALUES (997, 'sample-album-download-all', 'sample album for testing', 'sample');");
        $this->sql->executeStatement("INSERT INTO `download_rights` (`user`, `album`, `image`) VALUES ('0', 997, '*');");
        $this->sql->executeStatement("INSERT INTO `albums` (`id`, `name`, `description`, `location`) VALUES (998, 'sample album download some', 'sample album for testing', 'sample');");
        $this->sql->executeStatement("INSERT INTO `download_rights` (`user`, `album`, `image`) VALUES ('0', 998, '9982');");
        $this->sql->executeStatement("INSERT INTO `download_rights` (`user`, `album`, `image`) VALUES ('0', 998, '9983');");
        $this->sql->executeStatement("INSERT INTO `download_rights` (`user`, `album`, `image`) VALUES ('3', 998, '9981');");
        $this->sql->executeStatement("INSERT INTO `albums` (`id`, `name`, `description`, `location`) VALUES (999, 'sample-album-no-access', 'sample album for testing without any download access', 'sample');");

        $oldMask = umask(0);
        mkdir(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'content/albums/sample');
        chmod(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'content/albums/sample', 0777);
        mkdir(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'content/albums/sample/full');
        chmod(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'content/albums/sample/full', 0777);
        $counter = 0;
        foreach ($this->files as $file) {
            $this->sql->executeStatement("INSERT INTO `album_images` (`id`, `album`, `title`, `sequence`, `location`, `width`, `height`, `active`) VALUES ('997$counter', 997, '$file', $counter, '/albums/sample/$file', '600', '400', '1');");
            $this->sql->executeStatement("INSERT INTO `album_images` (`id`, `album`, `title`, `sequence`, `location`, `width`, `height`, `active`) VALUES ('998$counter', 998, '$file', $counter, '/albums/sample/$file', '600', '400', '1');");
            $this->sql->executeStatement("INSERT INTO `album_images` (`id`, `album`, `title`, `sequence`, `location`, `width`, `height`, `active`) VALUES ('999$counter', 999, '$file', $counter, '/albums/sample/$file', '600', '400', '1');");
            if ($counter != 4) {
                file_put_contents(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . "content/albums/sample/$file", "preview $file");
                chmod(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . "content/albums/sample/$file", 0777);
                file_put_contents(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . "content/albums/sample/full/$file", str_repeat("original $file", 1024));
                chmod(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . "content/albums/sample/full/$file", 0777);
            }
            $counter++;
        }
        umask($oldMask);

        // Ensure every single test starts with a completely clean mailbox slate!
        CustomAsserts::clearAllEmails();
    }

    /**
     * @throws Exception
     */
    public function tearDown(): void {
        $this->sql->executeStatement("DELETE FROM `albums` WHERE `albums`.`id` = 997");
        $this->sql->executeStatement("DELETE FROM `download_rights` WHERE `download_rights`.`album` = '997'");
        $this->sql->executeStatement("DELETE FROM `album_images` WHERE `album_images`.`album` = 997");
        $this->sql->executeStatement("DELETE FROM `favorites` WHERE `favorites`.`album` = 997");
        $this->sql->executeStatement("DELETE FROM `albums` WHERE `albums`.`id` = 998");
        $this->sql->executeStatement("DELETE FROM `download_rights` WHERE `download_rights`.`album` = '998'");
        $this->sql->executeStatement("DELETE FROM `album_images` WHERE `album_images`.`album` = 998");
        $this->sql->executeStatement("DELETE FROM `favorites` WHERE `favorites`.`album` = 998");
        $this->sql->executeStatement("DELETE FROM `albums` WHERE `albums`.`id` = 999");
        $this->sql->executeStatement("DELETE FROM `download_rights` WHERE `download_rights`.`album` = '999'");
        $this->sql->executeStatement("DELETE FROM `album_images` WHERE `album_images`.`album` = 999");
        $this->sql->executeStatement("DELETE FROM `favorites` WHERE `favorites`.`album` = 999");
        $count = $this->sql->getRow("SELECT MAX(`id`) AS `count` FROM `albums`;")['count'];
        $count++;
        $this->sql->executeStatement("ALTER TABLE `albums` AUTO_INCREMENT = $count;");
        $count = $this->sql->getRow("SELECT MAX(`id`) AS `count` FROM `album_images`;")['count'];
        $count++;
        $this->sql->executeStatement("ALTER TABLE `album_images` AUTO_INCREMENT = $count;");
        system("rm -rf " . escapeshellarg(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'content/albums/sample'));
        system("rm -f " . escapeshellarg(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'tmp/') . '*.zip');
        $this->sql->disconnect();
    }

    public function testDownloadAllStoresOriginalBytesAndSupportsSpaces(): void {
        $root = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'content/albums/sample';
        $name = 'file with spaces.png';
        $original = str_repeat('full-resolution image bytes', 4096);
        self::assertNotFalse(file_put_contents("$root/full/$name", $original));
        self::assertNotFalse(file_put_contents("$root/$name", 'preview'));
        $this->sql->executeStatement(
            "UPDATE album_images SET location = ?, title = ? WHERE id = 9970 AND album = 997",
            ["/albums/sample/$name", $name]
        );

        $response = $this->http->request('POST', 'api/download-selected-images.php', [
            'form_params' => ['what' => 'all', 'album' => 997]
        ]);
        self::assertSame(200, $response->getStatusCode());
        $body = json_decode($response->getBody(), true);
        self::assertArrayHasKey('file', $body);
        self::assertStringStartsWith('../tmp/', $body['file']);
        $archivePath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . substr($body['file'], 3);

        $zip = new ZipArchive();
        self::assertTrue($zip->open($archivePath));
        try {
            self::assertSame(4, $zip->numFiles);
            self::assertSame($original, $zip->getFromName($name));
            self::assertSame(str_repeat('original file.1.png', 1024), $zip->getFromName('file.1.png'));
            for ($i = 0; $i < $zip->numFiles; $i++) {
                self::assertSame(ZipArchive::CM_STORE, $zip->statIndex($i)['comp_method']);
            }
        } finally {
            $zip->close();
        }
    }

    public function testSeparateSelectionsDoNotShareAnArchive(): void {
        $all = $this->http->request('POST', 'api/download-selected-images.php', [
            'form_params' => ['what' => 'all', 'album' => 997]
        ]);
        $single = $this->http->request('POST', 'api/download-selected-images.php', [
            'form_params' => ['what' => '1', 'album' => 997]
        ]);
        self::assertSame(200, $all->getStatusCode());
        self::assertSame(200, $single->getStatusCode());
        $allPath = json_decode($all->getBody(), true)['file'];
        $singlePath = json_decode($single->getBody(), true)['file'];
        self::assertNotSame($allPath, $singlePath);

        $zip = new ZipArchive();
        $root = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;
        self::assertTrue($zip->open($root . substr($allPath, 3)));
        self::assertSame(4, $zip->numFiles);
        $zip->close();

        self::assertTrue($zip->open($root . substr($singlePath, 3)));
        self::assertSame(1, $zip->numFiles);
        self::assertSame('file.1.png', $zip->statIndex(0)['name']);
        $zip->close();
    }

    public function testZipFailureDoesNotReturnDownloadLink(): void {
        // Flattening two distinct paths with the same basename makes zip fail.
        $root = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'content/albums/sample';
        self::assertTrue(mkdir("$root/duplicate/full", 0755, true));
        self::assertNotFalse(file_put_contents("$root/duplicate/full/file.0.png", 'another original'));
        $this->sql->executeStatement(
            "UPDATE album_images SET location = ? WHERE id = 9971 AND album = 997",
            ['/albums/sample/duplicate/file.0.png']
        );

        $response = $this->http->request('POST', 'api/download-selected-images.php', [
            'form_params' => ['what' => 'all', 'album' => 997]
        ]);
        self::assertSame(500, $response->getStatusCode());
        $body = json_decode($response->getBody(), true);
        self::assertSame('Unable to create the download archive. Please try again.', $body['error']);
        self::assertArrayNotHasKey('file', $body);
        CustomAsserts::assertEmailCount(0);
    }

    /**
     * @throws GuzzleException
     */
    public function testNoWhat() {
        $response = $this->http->request('POST', 'api/download-selected-images.php');
        $this->assertEquals(400, $response->getStatusCode());
        $this->assertEquals("What to download is required", json_decode($response->getBody(), true)['error']);
        CustomAsserts::assertEmailCount(0);
    }

    /**
     * @throws GuzzleException
     */
    public function testBlankWhat() {
        $response = $this->http->request('POST', 'api/download-selected-images.php', [
            'form_params' => [
                'what' => ''
            ]
        ]);
        $this->assertEquals(400, $response->getStatusCode());
        $this->assertEquals("What to download can not be blank", json_decode($response->getBody(), true)['error']);
        CustomAsserts::assertEmailCount(0);
    }

    /**
     * @throws GuzzleException
     */
    public function testNoAlbum() {
        $response = $this->http->request('POST', 'api/download-selected-images.php', [
            'form_params' => [
                'what' => 'some-file'
            ]
        ]);
        $this->assertEquals(400, $response->getStatusCode());
        $this->assertEquals("Album id is required", json_decode($response->getBody(), true)['error']);
        CustomAsserts::assertEmailCount(0);
    }

    /**
     * @throws GuzzleException
     */
    public function testBlankAlbum() {
        $response = $this->http->request('POST', 'api/download-selected-images.php', [
            'form_params' => [
                'what' => 'some-file',
                'album' => ''
            ]
        ]);
        $this->assertEquals(400, $response->getStatusCode());
        $this->assertEquals("Album id can not be blank", json_decode($response->getBody(), true)['error']);
        CustomAsserts::assertEmailCount(0);
    }

    /**
     * @throws GuzzleException
     */
    public function testLetterAlbum() {
        $response = $this->http->request('POST', 'api/download-selected-images.php', [
            'form_params' => [
                'what' => 'some-file',
                'album' => 'a'
            ]
        ]);
        $this->assertEquals(400, $response->getStatusCode());
        $this->assertEquals("Album id does not match any albums", json_decode($response->getBody(), true)['error']);
        CustomAsserts::assertEmailCount(0);
    }

    /**
     * @throws GuzzleException
     */
    public function testBadAlbumId() {
        $response = $this->http->request('POST', 'api/download-selected-images.php', [
            'form_params' => [
                'what' => 'some-file',
                'album' => 9999
            ]
        ]);
        $this->assertEquals(400, $response->getStatusCode());
        $this->assertEquals("Album id does not match any albums", json_decode($response->getBody(), true)['error']);
        CustomAsserts::assertEmailCount(0);
    }

    /**
     * @throws GuzzleException
     * @throws ExceptionAlias
     */
    public function testUnAuthUserDownloadAllOpen() {
        $zipFile = null;
        try {
            $response = $this->http->request('POST', 'api/download-selected-images.php', [
                'form_params' => [
                    'what' => 'all',
                    'album' => 997
                ]
            ]);
            $this->assertEquals(200, $response->getStatusCode());
            $zipPath = json_decode($response->getBody(), true)['file'];
            $zipFile = str_replace(' ', '-', basename($zipPath));

            $this->assertStringStartsWith('../tmp/sample-album-download-all', $zipPath);
            CustomAsserts::dashedTimeWithin(10, explode('.', explode(' ', $zipPath, 2)[1])[0]);
            system("wget -q 'http://" . getenv('DB_HOST') . ":90/$zipPath' -O $zipFile");
            $this->assertTrue(file_exists($zipFile));
            $za = new ZipArchive();
            $za->open($zipFile);
            $this->assertEquals(4, $za->numFiles);
            for ($i = 0; $i < $za->numFiles; $i++) {
                $stat = $za->statIndex($i);
                $this->assertEquals("file.$i.png", $stat['name']);
            }

            CustomAsserts::assertEmailCount(1);
            CustomAsserts::assertEmailMatches(
                'actions@saperstonestudios.com',
                'actions@saperstonestudios.com',
                'Someone Downloaded Something',
                'This is an automatically generated message from Saperstone Studios

Downloads have been made from the sample-album-download-all album at %s://%s/user/album.php?album=997

file.0.png
file.1.png
file.2.png
file.3.png

Name: 
Email: 
Location: unknown (use %d.%d.%d.%d to manually lookup)
Browser: unknown unknown
Resolution: 
OS: unknown
Full UA: GuzzleHttp/7', "<html><body><p>This is an automatically generated message from Saperstone Studios</p><p>Downloads have been made from the <a href='%s://%s/user/album.php?album=997' target='_blank'>sample-album-download-all</a> album</p><p><ul><li>file.0.png</li><li>file.1.png</li><li>file.2.png</li><li>file.3.png</li></ul></p><br/><p><strong>Name</strong>: <br/><strong>Email</strong>: <a href='mailto:'></a><br/><strong>Location</strong>: unknown (use %d.%d.%d.%d to manually lookup)<br/><strong>Browser</strong>: unknown unknown<br/><strong>Resolution</strong>: <br/><strong>OS</strong>: unknown<br/><strong>Full UA</strong>: GuzzleHttp/7<br/></body></html>",
                'alternate-ci');
        } finally {
            unlink($zipFile);
        }
    }

    /**
     * @throws ExceptionAlias
     * @throws GuzzleException
     */
    public function testUnAuthUserDownloadFavoritesOpen() {
        $zipFile = null;
        try {
            $this->http->request('POST', 'api/set-favorite.php', [
                'form_params' => [
                    'album' => 997,
                    'image' => '0'
                ]
            ]);
            $this->http->request('POST', 'api/set-favorite.php', [
                'form_params' => [
                    'album' => 997,
                    'image' => '1'
                ]
            ]);
            $this->http->request('POST', 'api/set-favorite.php', [
                'form_params' => [
                    'album' => 997,
                    'image' => '2'
                ]
            ]);
            $response = $this->http->request('POST', 'api/download-selected-images.php', [
                'form_params' => [
                    'what' => 'favorites',
                    'album' => 997
                ]
            ]);
            $this->assertEquals(200, $response->getStatusCode());
            $zipPath = json_decode($response->getBody(), true)['file'];
            $zipFile = str_replace(' ', '-', basename($zipPath));

            $this->assertStringStartsWith('../tmp/sample-album-download-all', $zipPath);
            CustomAsserts::dashedTimeWithin(10, explode('.', explode(' ', $zipPath, 2)[1])[0]);
            system("wget -q 'http://" . getenv('DB_HOST') . ":90/$zipPath' -O $zipFile");
            $this->assertTrue(file_exists($zipFile));
            $za = new ZipArchive();
            $za->open($zipFile);
            $this->assertEquals(3, $za->numFiles);
            for ($i = 0; $i < $za->numFiles; $i++) {
                $stat = $za->statIndex($i);
                $this->assertEquals("file.$i.png", $stat['name']);
            }

            CustomAsserts::assertEmailCount(1);
            CustomAsserts::assertEmailMatches(
                'actions@saperstonestudios.com',
                'actions@saperstonestudios.com',
                'Someone Downloaded Something',
                'This is an automatically generated message from Saperstone Studios

Downloads have been made from the sample-album-download-all album at %s://%s/user/album.php?album=997

file.0.png
file.1.png
file.2.png

Name: 
Email: 
Location: unknown (use %d.%d.%d.%d to manually lookup)
Browser: unknown unknown
Resolution: 
OS: unknown
Full UA: GuzzleHttp/7', "<html><body><p>This is an automatically generated message from Saperstone Studios</p><p>Downloads have been made from the <a href='%s://%s/user/album.php?album=997' target='_blank'>sample-album-download-all</a> album</p><p><ul><li>file.0.png</li><li>file.1.png</li><li>file.2.png</li></ul></p><br/><p><strong>Name</strong>: <br/><strong>Email</strong>: <a href='mailto:'></a><br/><strong>Location</strong>: unknown (use %d.%d.%d.%d to manually lookup)<br/><strong>Browser</strong>: unknown unknown<br/><strong>Resolution</strong>: <br/><strong>OS</strong>: unknown<br/><strong>Full UA</strong>: GuzzleHttp/7<br/></body></html>",
                'alternate-ci');
        } finally {
            unlink($zipFile);
        }
    }

    /**
     * @throws ExceptionAlias
     * @throws GuzzleException
     */
    public function testUnAuthUserDownloadBadWhatOpen() {
        $zipFile = null;
        try {
            $response = $this->http->request('POST', 'api/download-selected-images.php', [
                'form_params' => [
                    'what' => 'abc1',
                    'album' => 997
                ]
            ]);
            $this->assertEquals(200, $response->getStatusCode());
            $zipPath = json_decode($response->getBody(), true)['file'];
            $zipFile = str_replace(' ', '-', basename($zipPath));

            $this->assertStringStartsWith('../tmp/sample-album-download-all', $zipPath);
            CustomAsserts::dashedTimeWithin(10, explode('.', explode(' ', $zipPath, 2)[1])[0]);
            system("wget -q 'http://" . getenv('DB_HOST') . ":90/$zipPath' -O $zipFile");
            $this->assertTrue(file_exists($zipFile));
            $za = new ZipArchive();
            $za->open($zipFile);
            $this->assertEquals(1, $za->numFiles);
            $this->assertEquals("file.0.png", $za->statIndex(0)['name']);

            CustomAsserts::assertEmailCount(1);
            CustomAsserts::assertEmailMatches(
                'actions@saperstonestudios.com',
                'actions@saperstonestudios.com', 'Someone Downloaded Something', 'This is an automatically generated message from Saperstone Studios

Downloads have been made from the sample-album-download-all album at %s://%s/user/album.php?album=997

file.0.png

Name: 
Email: 
Location: unknown (use %d.%d.%d.%d to manually lookup)
Browser: unknown unknown
Resolution: 
OS: unknown
Full UA: GuzzleHttp/7', "<html><body><p>This is an automatically generated message from Saperstone Studios</p><p>Downloads have been made from the <a href='%s://%s/user/album.php?album=997' target='_blank'>sample-album-download-all</a> album</p><p><ul><li>file.0.png</li></ul></p><br/><p><strong>Name</strong>: <br/><strong>Email</strong>: <a href='mailto:'></a><br/><strong>Location</strong>: unknown (use %d.%d.%d.%d to manually lookup)<br/><strong>Browser</strong>: unknown unknown<br/><strong>Resolution</strong>: <br/><strong>OS</strong>: unknown<br/><strong>Full UA</strong>: GuzzleHttp/7<br/></body></html>",
                'alternate-ci');
        } finally {
            unlink($zipFile);
        }
    }

    /**
     * @throws ExceptionAlias
     * @throws GuzzleException
     */
    public function testUnAuthUserDownloadSingleOpen() {
        $zipFile = null;
        try {
            $response = $this->http->request('POST', 'api/download-selected-images.php', [
                'form_params' => [
                    'what' => '1',
                    'album' => 997
                ]
            ]);
            $this->assertEquals(200, $response->getStatusCode());
            $zipPath = json_decode($response->getBody(), true)['file'];
            $zipFile = str_replace(' ', '-', basename($zipPath));

            $this->assertStringStartsWith('../tmp/sample-album-download-all', $zipPath);
            CustomAsserts::dashedTimeWithin(10, explode('.', explode(' ', $zipPath, 2)[1])[0]);
            system("wget -q 'http://" . getenv('DB_HOST') . ":90/$zipPath' -O $zipFile");
            $this->assertTrue(file_exists($zipFile));
            $za = new ZipArchive();
            $za->open($zipFile);
            $this->assertEquals(1, $za->numFiles);
            $this->assertEquals("file.1.png", $za->statIndex(0)['name']);


            CustomAsserts::assertEmailCount(1);
            CustomAsserts::assertEmailMatches(
                'actions@saperstonestudios.com',
                'actions@saperstonestudios.com', 'Someone Downloaded Something', 'This is an automatically generated message from Saperstone Studios

Downloads have been made from the sample-album-download-all album at %s://%s/user/album.php?album=997

file.1.png

Name: 
Email: 
Location: unknown (use %d.%d.%d.%d to manually lookup)
Browser: unknown unknown
Resolution: 
OS: unknown
Full UA: GuzzleHttp/7', "<html><body><p>This is an automatically generated message from Saperstone Studios</p><p>Downloads have been made from the <a href='%s://%s/user/album.php?album=997' target='_blank'>sample-album-download-all</a> album</p><p><ul><li>file.1.png</li></ul></p><br/><p><strong>Name</strong>: <br/><strong>Email</strong>: <a href='mailto:'></a><br/><strong>Location</strong>: unknown (use %d.%d.%d.%d to manually lookup)<br/><strong>Browser</strong>: unknown unknown<br/><strong>Resolution</strong>: <br/><strong>OS</strong>: unknown<br/><strong>Full UA</strong>: GuzzleHttp/7<br/></body></html>",
                'alternate-ci');
        } finally {
            unlink($zipFile);
        }
    }

    /**
     * @throws GuzzleException
     */
    public function testUnAuthUserDownloadSingleMissingOpen() {
        $response = $this->http->request('POST', 'api/download-selected-images.php', [
            'form_params' => [
                'what' => '4',
                'album' => 997
            ]
        ]);
        $this->assertEquals(500, $response->getStatusCode());
        $this->assertEquals("No files exist for you to download. Please <a class='gen' target='_blank' href='mailto:admin@saperstonestudios.com'>contact our System Administrators</a>.", json_decode($response->getBody(), true)['error']);
        CustomAsserts::assertEmailCount(0);
    }

    /**
     * @throws GuzzleException
     */
    public function testUnAuthUserDownloadSingleBadOpen() {
        $response = $this->http->request('POST', 'api/download-selected-images.php', [
            'form_params' => [
                'what' => '5',
                'album' => 997
            ]
        ]);
        $this->assertEquals(400, $response->getStatusCode());
        $this->assertEquals('There are no files available for you to download. Please purchase rights to the images you tried to download, and try again.', json_decode($response->getBody(), true)['error']);
        CustomAsserts::assertEmailCount(0);
    }

    /**
     * @throws ExceptionAlias
     * @throws GuzzleException
     */
    public function testUnAuthUserDownloadAllLimited() {
        $zipFile = null;
        try {
            $response = $this->http->request('POST', 'api/download-selected-images.php', [
                'form_params' => [
                    'what' => 'all',
                    'album' => 998
                ]
            ]);
            $this->assertEquals(200, $response->getStatusCode());
            $zipPath = json_decode($response->getBody(), true)['file'];
            $zipFile = str_replace(' ', '-', basename($zipPath));

            $this->assertStringStartsWith('../tmp/sample album download some', $zipPath);
            $zipPathParts = preg_split('/[\s.]+/', trim($zipPath), -1, PREG_SPLIT_NO_EMPTY);
            CustomAsserts::dashedTimeWithin(10, $zipPathParts[4] . " " . $zipPathParts[5]);
            system("wget -q 'http://" . getenv('DB_HOST') . ":90/$zipPath' -O $zipFile");
            $this->assertTrue(file_exists($zipFile));
            $za = new ZipArchive();
            $za->open($zipFile);
            $this->assertEquals(2, $za->numFiles);
            $this->assertEquals("file.2.png", $za->statIndex(0)['name']);
            $this->assertEquals("file.3.png", $za->statIndex(1)['name']);

            CustomAsserts::assertEmailCount(1);
            CustomAsserts::assertEmailMatches(
                'actions@saperstonestudios.com',
                'actions@saperstonestudios.com',
                'Someone Downloaded Something',
                'This is an automatically generated message from Saperstone Studios

Downloads have been made from the sample album download some album at %s://%s/user/album.php?album=998

file.2.png
file.3.png

Name: 
Email: 
Location: unknown (use %d.%d.%d.%d to manually lookup)
Browser: unknown unknown
Resolution: 
OS: unknown
Full UA: GuzzleHttp/7', "<html><body><p>This is an automatically generated message from Saperstone Studios</p><p>Downloads have been made from the <a href='%s://%s/user/album.php?album=998' target='_blank'>sample album download some</a> album</p><p><ul><li>file.2.png</li><li>file.3.png</li></ul></p><br/><p><strong>Name</strong>: <br/><strong>Email</strong>: <a href='mailto:'></a><br/><strong>Location</strong>: unknown (use %d.%d.%d.%d to manually lookup)<br/><strong>Browser</strong>: unknown unknown<br/><strong>Resolution</strong>: <br/><strong>OS</strong>: unknown<br/><strong>Full UA</strong>: GuzzleHttp/7<br/></body></html>",
                'alternate-ci');
        } finally {
            unlink($zipFile);
        }
    }

    /**
     * @throws ExceptionAlias
     * @throws GuzzleException
     */
    public function testUnAuthUserDownloadFavoritesLimited() {
        $zipFile = null;
        try {
            $this->http->request('POST', 'api/set-favorite.php', [
                'form_params' => [
                    'album' => 998,
                    'image' => '0'
                ]
            ]);
            $this->http->request('POST', 'api/set-favorite.php', [
                'form_params' => [
                    'album' => 998,
                    'image' => '1'
                ]
            ]);
            $this->http->request('POST', 'api/set-favorite.php', [
                'form_params' => [
                    'album' => 998,
                    'image' => '2'
                ]
            ]);
            $response = $this->http->request('POST', 'api/download-selected-images.php', [
                'form_params' => [
                    'what' => 'favorites',
                    'album' => 998
                ]
            ]);
            $this->assertEquals(200, $response->getStatusCode());
            $zipPath = json_decode($response->getBody(), true)['file'];
            $zipFile = str_replace(' ', '-', basename($zipPath));

            $this->assertStringStartsWith('../tmp/sample album download some', $zipPath);
            $zipPathParts = preg_split('/[\s.]+/', trim($zipPath), -1, PREG_SPLIT_NO_EMPTY);
            CustomAsserts::dashedTimeWithin(10, $zipPathParts[4] . " " . $zipPathParts[5]);
            system("wget -q 'http://" . getenv('DB_HOST') . ":90/$zipPath' -O $zipFile");
            $this->assertTrue(file_exists($zipFile));
            $za = new ZipArchive();
            $za->open($zipFile);
            $this->assertEquals(1, $za->numFiles);
            $this->assertEquals("file.2.png", $za->statIndex(0)['name']);

            CustomAsserts::assertEmailCount(1);
            CustomAsserts::assertEmailMatches(
                'actions@saperstonestudios.com',
                'actions@saperstonestudios.com',
                'Someone Downloaded Something',
                'This is an automatically generated message from Saperstone Studios

Downloads have been made from the sample album download some album at %s://%s/user/album.php?album=998

file.2.png

Name: 
Email: 
Location: unknown (use %d.%d.%d.%d to manually lookup)
Browser: unknown unknown
Resolution: 
OS: unknown
Full UA: GuzzleHttp/7', "<html><body><p>This is an automatically generated message from Saperstone Studios</p><p>Downloads have been made from the <a href='%s://%s/user/album.php?album=998' target='_blank'>sample album download some</a> album</p><p><ul><li>file.2.png</li></ul></p><br/><p><strong>Name</strong>: <br/><strong>Email</strong>: <a href='mailto:'></a><br/><strong>Location</strong>: unknown (use %d.%d.%d.%d to manually lookup)<br/><strong>Browser</strong>: unknown unknown<br/><strong>Resolution</strong>: <br/><strong>OS</strong>: unknown<br/><strong>Full UA</strong>: GuzzleHttp/7<br/></body></html>",
                'alternate-ci');
        } finally {
            unlink($zipFile);
        }
    }

    /**
     * @throws ExceptionAlias
     * @throws GuzzleException
     */
    public function testUnAuthUserDownloadSingleGoodLimited() {
        $zipFile = null;
        try {
            $response = $this->http->request('POST', 'api/download-selected-images.php', [
                'form_params' => [
                    'what' => '2',
                    'album' => 998
                ]
            ]);
            $this->assertEquals(200, $response->getStatusCode());
            $zipPath = json_decode($response->getBody(), true)['file'];
            $zipFile = str_replace(' ', '-', basename($zipPath));

            $this->assertStringStartsWith('../tmp/sample album download some', $zipPath);
            $zipPathParts = preg_split('/[\s.]+/', trim($zipPath), -1, PREG_SPLIT_NO_EMPTY);
            CustomAsserts::dashedTimeWithin(10, $zipPathParts[4] . " " . $zipPathParts[5]);
            system("wget -q 'http://" . getenv('DB_HOST') . ":90/$zipPath' -O $zipFile");
            $this->assertTrue(file_exists($zipFile));
            $za = new ZipArchive();
            $za->open($zipFile);
            $this->assertEquals(1, $za->numFiles);
            $this->assertEquals("file.2.png", $za->statIndex(0)['name']);

            CustomAsserts::assertEmailCount(1);
            CustomAsserts::assertEmailMatches(
                'actions@saperstonestudios.com',
                'actions@saperstonestudios.com',
                'Someone Downloaded Something',
                'This is an automatically generated message from Saperstone Studios

Downloads have been made from the sample album download some album at %s://%s/user/album.php?album=998

file.2.png

Name: 
Email: 
Location: unknown (use %d.%d.%d.%d to manually lookup)
Browser: unknown unknown
Resolution: 
OS: unknown
Full UA: GuzzleHttp/7', "<html><body><p>This is an automatically generated message from Saperstone Studios</p><p>Downloads have been made from the <a href='%s://%s/user/album.php?album=998' target='_blank'>sample album download some</a> album</p><p><ul><li>file.2.png</li></ul></p><br/><p><strong>Name</strong>: <br/><strong>Email</strong>: <a href='mailto:'></a><br/><strong>Location</strong>: unknown (use %d.%d.%d.%d to manually lookup)<br/><strong>Browser</strong>: unknown unknown<br/><strong>Resolution</strong>: <br/><strong>OS</strong>: unknown<br/><strong>Full UA</strong>: GuzzleHttp/7<br/></body></html>",
                'alternate-ci');
        } finally {
            unlink($zipFile);
        }
    }

    /**
     * @throws GuzzleException
     */
    public function testUnAuthUserDownloadSingleBadLimited() {
        $response = $this->http->request('POST', 'api/download-selected-images.php', [
            'form_params' => [
                'what' => '1',
                'album' => 998
            ]
        ]);
        $this->assertEquals(400, $response->getStatusCode());
        $this->assertEquals('There are no files available for you to download. Please purchase rights to the images you tried to download, and try again.', json_decode($response->getBody(), true)['error']);
        CustomAsserts::assertEmailCount(0);
    }

    /**
     * @throws GuzzleException
     */
    public function testUnAuthUserDownloadAllClosed() {
        try {
            $this->http->request('POST', 'api/download-selected-images.php', [
                'form_params' => [
                    'what' => 'all',
                    'album' => 999
                ]
            ]);
            self::fail('Expected authorization request to be rejected');
        } catch (ClientException $e) {
            $this->assertEquals(401, $e->getResponse()->getStatusCode());
            $this->assertEquals("", $e->getResponse()->getBody());
            CustomAsserts::assertEmailCount(0);
        }
    }

    /**
     * @throws GuzzleException
     */
    public function testUnAuthUserDownloadFavoritesClosed() {
        try {
            $this->http->request('POST', 'api/download-selected-images.php', [
                'form_params' => [
                    'what' => 'favorites',
                    'album' => 999
                ]
            ]);
            self::fail('Expected authorization request to be rejected');
        } catch (ClientException $e) {
            $this->assertEquals(401, $e->getResponse()->getStatusCode());
            $this->assertEquals("", $e->getResponse()->getBody());
            CustomAsserts::assertEmailCount(0);
        }
    }

    /**
     * @throws GuzzleException
     */
    public function testUnAuthUserDownloadSingleClosed() {
        try {
            $this->http->request('POST', 'api/download-selected-images.php', [
                'form_params' => [
                    'what' => '1',
                    'album' => 999
                ]
            ]);
            self::fail('Expected authorization request to be rejected');
        } catch (ClientException $e) {
            $this->assertEquals(401, $e->getResponse()->getStatusCode());
            $this->assertEquals("", $e->getResponse()->getBody());
            CustomAsserts::assertEmailCount(0);
        }
    }

    /**
     * @throws ExceptionAlias
     * @throws GuzzleException
     */
    public function testAuthUserDownloadAllOpen() {
        $zipFile = null;
        try {
            $cookieJar = CookieJar::fromArray([
                'hash' => '5510b5e6fffd897c234cafe499f76146'
            ], getenv('DB_HOST'));
            $response = $this->http->request('POST', 'api/download-selected-images.php', [
                'form_params' => [
                    'what' => 'all',
                    'album' => 997
                ],
                'cookies' => $cookieJar
            ]);
            $this->assertEquals(200, $response->getStatusCode());
            $zipPath = json_decode($response->getBody(), true)['file'];
            $zipFile = str_replace(' ', '-', basename($zipPath));

            $this->assertStringStartsWith('../tmp/sample-album-download-all', $zipPath);
            $zipPathParts = preg_split('/[\s.]+/', trim($zipPath), -1, PREG_SPLIT_NO_EMPTY);
            CustomAsserts::dashedTimeWithin(10, $zipPathParts[1] . " " . $zipPathParts[2]);
            system("wget -q 'http://" . getenv('DB_HOST') . ":90/$zipPath' -O $zipFile");
            $this->assertTrue(file_exists($zipFile));
            $za = new ZipArchive();
            $za->open($zipFile);
            $this->assertEquals(4, $za->numFiles);
            for ($i = 0; $i < $za->numFiles; $i++) {
                $stat = $za->statIndex($i);
                $this->assertEquals("file.$i.png", $stat['name']);
            }

            CustomAsserts::assertEmailCount(1);
            CustomAsserts::assertEmailMatches(
                'actions@saperstonestudios.com',
                'actions@saperstonestudios.com',
                'Someone Downloaded Something',
                'This is an automatically generated message from Saperstone Studios

Downloads have been made from the sample-album-download-all album at %s://%s/user/album.php?album=997

file.0.png
file.1.png
file.2.png
file.3.png

Name: Download User
Email: email@example.org
Location: unknown (use %d.%d.%d.%d to manually lookup)
Browser: unknown unknown
Resolution: 
OS: unknown
Full UA: GuzzleHttp/7', "<html><body><p>This is an automatically generated message from Saperstone Studios</p><p>Downloads have been made from the <a href='%s://%s/user/album.php?album=997' target='_blank'>sample-album-download-all</a> album</p><p><ul><li>file.0.png</li><li>file.1.png</li><li>file.2.png</li><li>file.3.png</li></ul></p><br/><p><strong>Name</strong>: Download User<br/><strong>Email</strong>: <a href='mailto:email@example.org'>email@example.org</a><br/><strong>Location</strong>: unknown (use %d.%d.%d.%d to manually lookup)<br/><strong>Browser</strong>: unknown unknown<br/><strong>Resolution</strong>: <br/><strong>OS</strong>: unknown<br/><strong>Full UA</strong>: GuzzleHttp/7<br/></body></html>",
                'alternate-ci');
        } finally {
            unlink($zipFile);
        }
    }

    /**
     * @throws ExceptionAlias
     * @throws GuzzleException
     */
    public function testAuthUserDownloadFavoritesOpen() {
        $zipFile = null;
        try {
            $cookieJar = CookieJar::fromArray([
                'hash' => '5510b5e6fffd897c234cafe499f76146'
            ], getenv('DB_HOST'));
            $this->http->request('POST', 'api/set-favorite.php', [
                'form_params' => [
                    'album' => 997,
                    'image' => '0'
                ],
                'cookies' => $cookieJar
            ]);
            $this->http->request('POST', 'api/set-favorite.php', [
                'form_params' => [
                    'album' => 997,
                    'image' => '1'
                ],
                'cookies' => $cookieJar
            ]);
            $this->http->request('POST', 'api/set-favorite.php', [
                'form_params' => [
                    'album' => 997,
                    'image' => '2'
                ],
                'cookies' => $cookieJar
            ]);
            $response = $this->http->request('POST', 'api/download-selected-images.php', [
                'form_params' => [
                    'what' => 'favorites',
                    'album' => 997
                ],
                'cookies' => $cookieJar
            ]);
            $this->assertEquals(200, $response->getStatusCode());
            $zipPath = json_decode($response->getBody(), true)['file'];
            $zipFile = str_replace(' ', '-', basename($zipPath));

            $this->assertStringStartsWith('../tmp/sample-album-download-all', $zipPath);
            $zipPathParts = preg_split('/[\s.]+/', trim($zipPath), -1, PREG_SPLIT_NO_EMPTY);
            CustomAsserts::dashedTimeWithin(10, $zipPathParts[1] . " " . $zipPathParts[2]);
            system("wget -q 'http://" . getenv('DB_HOST') . ":90/$zipPath' -O $zipFile ");
            $this->assertTrue(file_exists($zipFile));
            $za = new ZipArchive();
            $za->open($zipFile);
            $this->assertEquals(3, $za->numFiles);
            for ($i = 0; $i < $za->numFiles; $i++) {
                $stat = $za->statIndex($i);
                $this->assertEquals("file.$i.png", $stat['name']);
            }

            CustomAsserts::assertEmailCount(1);
            CustomAsserts::assertEmailMatches(
                'actions@saperstonestudios.com',
                'actions@saperstonestudios.com',
                'Someone Downloaded Something',
                'This is an automatically generated message from Saperstone Studios

Downloads have been made from the sample-album-download-all album at %s://%s/user/album.php?album=997

file.0.png
file.1.png
file.2.png

Name: Download User
Email: email@example.org
Location: unknown (use %d.%d.%d.%d to manually lookup)
Browser: unknown unknown
Resolution: 
OS: unknown
Full UA: GuzzleHttp/7', "<html><body><p>This is an automatically generated message from Saperstone Studios</p><p>Downloads have been made from the <a href='%s://%s/user/album.php?album=997' target='_blank'>sample-album-download-all</a> album</p><p><ul><li>file.0.png</li><li>file.1.png</li><li>file.2.png</li></ul></p><br/><p><strong>Name</strong>: Download User<br/><strong>Email</strong>: <a href='mailto:email@example.org'>email@example.org</a><br/><strong>Location</strong>: unknown (use %d.%d.%d.%d to manually lookup)<br/><strong>Browser</strong>: unknown unknown<br/><strong>Resolution</strong>: <br/><strong>OS</strong>: unknown<br/><strong>Full UA</strong>: GuzzleHttp/7<br/></body></html>",
                'alternate-ci');
        } finally {
            unlink($zipFile);
        }
    }

    /**
     * @throws ExceptionAlias
     * @throws GuzzleException
     */
    public function testAuthUserDownloadSingleOpen() {
        $zipFile = null;
        try {
            $cookieJar = CookieJar::fromArray([
                'hash' => '5510b5e6fffd897c234cafe499f76146'
            ], getenv('DB_HOST'));
            $response = $this->http->request('POST', 'api/download-selected-images.php', [
                'form_params' => [
                    'what' => '1',
                    'album' => 997
                ],
                'cookies' => $cookieJar
            ]);
            $this->assertEquals(200, $response->getStatusCode());
            $zipPath = json_decode($response->getBody(), true)['file'];
            $zipFile = str_replace(' ', '-', basename($zipPath));

            $this->assertStringStartsWith('../tmp/sample-album-download-all', $zipPath);
            $zipPathParts = preg_split('/[\s.]+/', trim($zipPath), -1, PREG_SPLIT_NO_EMPTY);
            CustomAsserts::dashedTimeWithin(10, $zipPathParts[1] . " " . $zipPathParts[2]);
            system("wget -q 'http://" . getenv('DB_HOST') . ":90/$zipPath' -O $zipFile");
            $this->assertTrue(file_exists($zipFile));
            $za = new ZipArchive();
            $za->open($zipFile);
            $this->assertEquals(1, $za->numFiles);
            $this->assertEquals("file.1.png", $za->statIndex(0)['name']);

            CustomAsserts::assertEmailCount(1);
            CustomAsserts::assertEmailMatches(
                'actions@saperstonestudios.com',
                'actions@saperstonestudios.com',
                'Someone Downloaded Something',
                'This is an automatically generated message from Saperstone Studios

Downloads have been made from the sample-album-download-all album at %s://%s/user/album.php?album=997

file.1.png

Name: Download User
Email: email@example.org
Location: unknown (use %d.%d.%d.%d to manually lookup)
Browser: unknown unknown
Resolution: 
OS: unknown
Full UA: GuzzleHttp/7', "<html><body><p>This is an automatically generated message from Saperstone Studios</p><p>Downloads have been made from the <a href='%s://%s/user/album.php?album=997' target='_blank'>sample-album-download-all</a> album</p><p><ul><li>file.1.png</li></ul></p><br/><p><strong>Name</strong>: Download User<br/><strong>Email</strong>: <a href='mailto:email@example.org'>email@example.org</a><br/><strong>Location</strong>: unknown (use %d.%d.%d.%d to manually lookup)<br/><strong>Browser</strong>: unknown unknown<br/><strong>Resolution</strong>: <br/><strong>OS</strong>: unknown<br/><strong>Full UA</strong>: GuzzleHttp/7<br/></body></html>",
                'alternate-ci');
        } finally {
            unlink($zipFile);
        }
    }

    /**
     * @throws ExceptionAlias
     * @throws GuzzleException
     */
    public function testAuthUserDownloadAllLimited() {
        $zipFile = null;
        try {
            $cookieJar = CookieJar::fromArray([
                'hash' => '5510b5e6fffd897c234cafe499f76146'
            ], getenv('DB_HOST'));
            $response = $this->http->request('POST', 'api/download-selected-images.php', [
                'form_params' => [
                    'what' => 'all',
                    'album' => 998
                ],
                'cookies' => $cookieJar
            ]);
            $this->assertEquals(200, $response->getStatusCode());
            $x = (string)$response->getBody();
            $zipPath = json_decode($response->getBody(), true)['file'];
            $zipFile = str_replace(' ', '-', basename($zipPath));

            $this->assertStringStartsWith('../tmp/sample album download some', $zipPath);
            $zipPathParts = preg_split('/[\s.]+/', trim($zipPath), -1, PREG_SPLIT_NO_EMPTY);
            CustomAsserts::dashedTimeWithin(10, $zipPathParts[4] . " " . $zipPathParts[5]);
            system("wget -q 'http://" . getenv('DB_HOST') . ":90/$zipPath' -O $zipFile");
            $this->assertTrue(file_exists($zipFile));
            $za = new ZipArchive();
            $za->open($zipFile);
            $this->assertEquals(3, $za->numFiles);
            $this->assertEquals("file.1.png", $za->statIndex(0)['name']);
            $this->assertEquals("file.2.png", $za->statIndex(1)['name']);
            $this->assertEquals("file.3.png", $za->statIndex(2)['name']);

            CustomAsserts::assertEmailCount(1);
            CustomAsserts::assertEmailMatches(
                'actions@saperstonestudios.com',
                'actions@saperstonestudios.com',
                'Someone Downloaded Something',
                'This is an automatically generated message from Saperstone Studios

Downloads have been made from the sample album download some album at %s://%s/user/album.php?album=998

file.1.png
file.2.png
file.3.png

Name: Download User
Email: email@example.org
Location: unknown (use %d.%d.%d.%d to manually lookup)
Browser: unknown unknown
Resolution: 
OS: unknown
Full UA: GuzzleHttp/7', "<html><body><p>This is an automatically generated message from Saperstone Studios</p><p>Downloads have been made from the <a href='%s://%s/user/album.php?album=998' target='_blank'>sample album download some</a> album</p><p><ul><li>file.1.png</li><li>file.2.png</li><li>file.3.png</li></ul></p><br/><p><strong>Name</strong>: Download User<br/><strong>Email</strong>: <a href='mailto:email@example.org'>email@example.org</a><br/><strong>Location</strong>: unknown (use %d.%d.%d.%d to manually lookup)<br/><strong>Browser</strong>: unknown unknown<br/><strong>Resolution</strong>: <br/><strong>OS</strong>: unknown<br/><strong>Full UA</strong>: GuzzleHttp/7<br/></body></html>",
                'alternate-ci');
        } finally {
            unlink($zipFile);
        }
    }

    /**
     * @throws ExceptionAlias
     * @throws GuzzleException
     */
    public function testAuthUserDownloadFavoritesLimited() {
        $zipFile = null;
        try {
            $cookieJar = CookieJar::fromArray([
                'hash' => '5510b5e6fffd897c234cafe499f76146'
            ], getenv('DB_HOST'));
            $this->http->request('POST', 'api/set-favorite.php', [
                'form_params' => [
                    'album' => 998,
                    'image' => '0'
                ],
                'cookies' => $cookieJar
            ]);
            $this->http->request('POST', 'api/set-favorite.php', [
                'form_params' => [
                    'album' => 998,
                    'image' => '1'
                ],
                'cookies' => $cookieJar
            ]);
            $this->http->request('POST', 'api/set-favorite.php', [
                'form_params' => [
                    'album' => 998,
                    'image' => '2'
                ],
                'cookies' => $cookieJar
            ]);
            $response = $this->http->request('POST', 'api/download-selected-images.php', [
                'form_params' => [
                    'what' => 'favorites',
                    'album' => 998
                ],
                'cookies' => $cookieJar
            ]);
            $this->assertEquals(200, $response->getStatusCode());
            $zipPath = json_decode($response->getBody(), true)['file'];
            $zipFile = str_replace(' ', '-', basename($zipPath));

            $this->assertStringStartsWith('../tmp/sample album download some', $zipPath);
            $zipPathParts = preg_split('/[\s.]+/', trim($zipPath), -1, PREG_SPLIT_NO_EMPTY);
            CustomAsserts::dashedTimeWithin(10, $zipPathParts[4] . " " . $zipPathParts[5]);
            system("wget -q 'http://" . getenv('DB_HOST') . ":90/$zipPath' -O $zipFile");
            $this->assertTrue(file_exists($zipFile));
            $za = new ZipArchive();
            $za->open($zipFile);
            $this->assertEquals(2, $za->numFiles);
            $this->assertEquals("file.1.png", $za->statIndex(0)['name']);
            $this->assertEquals("file.2.png", $za->statIndex(1)['name']);

            CustomAsserts::assertEmailCount(1);
            CustomAsserts::assertEmailMatches(
                'actions@saperstonestudios.com',
                'actions@saperstonestudios.com',
                'Someone Downloaded Something',
                'This is an automatically generated message from Saperstone Studios

Downloads have been made from the sample album download some album at %s://%s/user/album.php?album=998

file.1.png
file.2.png

Name: Download User
Email: email@example.org
Location: unknown (use %d.%d.%d.%d to manually lookup)
Browser: unknown unknown
Resolution: 
OS: unknown
Full UA: GuzzleHttp/7', "<html><body><p>This is an automatically generated message from Saperstone Studios</p><p>Downloads have been made from the <a href='%s://%s/user/album.php?album=998' target='_blank'>sample album download some</a> album</p><p><ul><li>file.1.png</li><li>file.2.png</li></ul></p><br/><p><strong>Name</strong>: Download User<br/><strong>Email</strong>: <a href='mailto:email@example.org'>email@example.org</a><br/><strong>Location</strong>: unknown (use %d.%d.%d.%d to manually lookup)<br/><strong>Browser</strong>: unknown unknown<br/><strong>Resolution</strong>: <br/><strong>OS</strong>: unknown<br/><strong>Full UA</strong>: GuzzleHttp/7<br/></body></html>",
                'alternate-ci');
        } finally {
            unlink($zipFile);
        }
    }

    /**
     * @throws ExceptionAlias
     * @throws GuzzleException
     */
    public function testAuthUserDownloadSingleGoodLimited() {
        $zipFile = null;
        try {
            $cookieJar = CookieJar::fromArray([
                'hash' => '5510b5e6fffd897c234cafe499f76146'
            ], getenv('DB_HOST'));
            $response = $this->http->request('POST', 'api/download-selected-images.php', [
                'form_params' => [
                    'what' => '2',
                    'album' => 998
                ],
                'cookies' => $cookieJar
            ]);
            $this->assertEquals(200, $response->getStatusCode());
            $zipPath = json_decode($response->getBody(), true)['file'];
            $zipFile = str_replace(' ', '-', basename($zipPath));

            $this->assertStringStartsWith('../tmp/sample album download some', $zipPath);
            $zipPathParts = preg_split('/[\s.]+/', trim($zipPath), -1, PREG_SPLIT_NO_EMPTY);
            CustomAsserts::dashedTimeWithin(10, $zipPathParts[4] . " " . $zipPathParts[5]);
            system("wget -q 'http://" . getenv('DB_HOST') . ":90/$zipPath' -O $zipFile");
            $this->assertTrue(file_exists($zipFile));
            $za = new ZipArchive();
            $za->open($zipFile);
            $this->assertEquals(1, $za->numFiles);
            $this->assertEquals("file.2.png", $za->statIndex(0)['name']);

            CustomAsserts::assertEmailCount(1);
            CustomAsserts::assertEmailMatches(
                'actions@saperstonestudios.com',
                'actions@saperstonestudios.com',
                'Someone Downloaded Something',
                'This is an automatically generated message from Saperstone Studios

Downloads have been made from the sample album download some album at %s://%s/user/album.php?album=998

file.2.png

Name: Download User
Email: email@example.org
Location: unknown (use %d.%d.%d.%d to manually lookup)
Browser: unknown unknown
Resolution: 
OS: unknown
Full UA: GuzzleHttp/7', "<html><body><p>This is an automatically generated message from Saperstone Studios</p><p>Downloads have been made from the <a href='%s://%s/user/album.php?album=998' target='_blank'>sample album download some</a> album</p><p><ul><li>file.2.png</li></ul></p><br/><p><strong>Name</strong>: Download User<br/><strong>Email</strong>: <a href='mailto:email@example.org'>email@example.org</a><br/><strong>Location</strong>: unknown (use %d.%d.%d.%d to manually lookup)<br/><strong>Browser</strong>: unknown unknown<br/><strong>Resolution</strong>: <br/><strong>OS</strong>: unknown<br/><strong>Full UA</strong>: GuzzleHttp/7<br/></body></html>",
                'alternate-ci');
        } finally {
            unlink($zipFile);
        }
    }

    /**
     * @throws ExceptionAlias
     * @throws GuzzleException
     */
    public function testAuthUserDownloadSingleGoodOtherLimited() {
        $zipFile = null;
        try {
            $cookieJar = CookieJar::fromArray([
                'hash' => '5510b5e6fffd897c234cafe499f76146'
            ], getenv('DB_HOST'));
            $response = $this->http->request('POST', 'api/download-selected-images.php', [
                'form_params' => [
                    'what' => '1',
                    'album' => 998
                ],
                'cookies' => $cookieJar
            ]);
            $this->assertEquals(200, $response->getStatusCode());
            $zipPath = json_decode($response->getBody(), true)['file'];
            $zipFile = str_replace(' ', '-', basename($zipPath));

            $this->assertStringStartsWith('../tmp/sample album download some', $zipPath);
            $zipPathParts = preg_split('/[\s.]+/', trim($zipPath), -1, PREG_SPLIT_NO_EMPTY);
            CustomAsserts::dashedTimeWithin(10, $zipPathParts[4] . " " . $zipPathParts[5]);
            system("wget -q 'http://" . getenv('DB_HOST') . ":90/$zipPath' -O $zipFile");
            $this->assertTrue(file_exists($zipFile));
            $za = new ZipArchive();
            $za->open($zipFile);
            $this->assertEquals(1, $za->numFiles);
            $this->assertEquals("file.1.png", $za->statIndex(0)['name']);

            CustomAsserts::assertEmailCount(1);
            CustomAsserts::assertEmailMatches(
                'actions@saperstonestudios.com',
                'actions@saperstonestudios.com',
                'Someone Downloaded Something',
                'This is an automatically generated message from Saperstone Studios

Downloads have been made from the sample album download some album at %s://%s/user/album.php?album=998

file.1.png

Name: Download User
Email: email@example.org
Location: unknown (use %d.%d.%d.%d to manually lookup)
Browser: unknown unknown
Resolution: 
OS: unknown
Full UA: GuzzleHttp/7', "<html><body><p>This is an automatically generated message from Saperstone Studios</p><p>Downloads have been made from the <a href='%s://%s/user/album.php?album=998' target='_blank'>sample album download some</a> album</p><p><ul><li>file.1.png</li></ul></p><br/><p><strong>Name</strong>: Download User<br/><strong>Email</strong>: <a href='mailto:email@example.org'>email@example.org</a><br/><strong>Location</strong>: unknown (use %d.%d.%d.%d to manually lookup)<br/><strong>Browser</strong>: unknown unknown<br/><strong>Resolution</strong>: <br/><strong>OS</strong>: unknown<br/><strong>Full UA</strong>: GuzzleHttp/7<br/></body></html>",
                'alternate-ci');
        } finally {
            unlink($zipFile);
        }
    }

    /**
     * @throws GuzzleException
     */
    public function testAuthUserDownloadSingleBadLimited() {
        $cookieJar = CookieJar::fromArray([
            'hash' => '5510b5e6fffd897c234cafe499f76146'
        ], getenv('DB_HOST'));
        $response = $this->http->request('POST', 'api/download-selected-images.php', [
            'form_params' => [
                'what' => '4',
                'album' => 998
            ],
            'cookies' => $cookieJar
        ]);
        $this->assertEquals(400, $response->getStatusCode());
        $this->assertEquals('There are no files available for you to download. Please purchase rights to the images you tried to download, and try again.', json_decode($response->getBody(), true)['error']);
        CustomAsserts::assertEmailCount(0);
    }

    /**
     * @throws GuzzleException
     */
    public function testAuthUserDownloadAllClosed() {
        $cookieJar = CookieJar::fromArray([
            'hash' => '5510b5e6fffd897c234cafe499f76146'
        ], getenv('DB_HOST'));
        $response = $this->http->request('POST', 'api/download-selected-images.php', [
            'form_params' => [
                'what' => 'all',
                'album' => 999
            ],
            'cookies' => $cookieJar
        ]);
        $this->assertEquals(400, $response->getStatusCode());
        $this->assertEquals('There are no files available for you to download. Please purchase rights to the images you tried to download, and try again.', json_decode($response->getBody(), true)['error']);
        CustomAsserts::assertEmailCount(0);
    }

    /**
     * @throws GuzzleException
     */
    public function testAuthUserDownloadFavoritesClosed() {
        $cookieJar = CookieJar::fromArray([
            'hash' => '5510b5e6fffd897c234cafe499f76146'
        ], getenv('DB_HOST'));
        $this->http->request('POST', 'api/set-favorite.php', [
            'form_params' => [
                'album' => 999,
                'image' => '0'
            ],
            'cookies' => $cookieJar
        ]);
        $this->http->request('POST', 'api/set-favorite.php', [
            'form_params' => [
                'album' => 999,
                'image' => '1'
            ],
            'cookies' => $cookieJar
        ]);
        $this->http->request('POST', 'api/set-favorite.php', [
            'form_params' => [
                'album' => 999,
                'image' => '2'
            ],
            'cookies' => $cookieJar
        ]);
        $response = $this->http->request('POST', 'api/download-selected-images.php', [
            'form_params' => [
                'what' => 'favorites',
                'album' => 999
            ],
            'cookies' => $cookieJar
        ]);
        $this->assertEquals(400, $response->getStatusCode());
        $this->assertEquals('There are no files available for you to download. Please purchase rights to the images you tried to download, and try again.', json_decode($response->getBody(), true)['error']);
        CustomAsserts::assertEmailCount(0);
    }

    /**
     * @throws GuzzleException
     */
    public function testAuthUserDownloadSingleClosed() {
        $cookieJar = CookieJar::fromArray([
            'hash' => '5510b5e6fffd897c234cafe499f76146'
        ], getenv('DB_HOST'));
        $response = $this->http->request('POST', 'api/download-selected-images.php', [
            'form_params' => [
                'what' => '1',
                'album' => 999
            ],
            'cookies' => $cookieJar
        ]);
        $this->assertEquals(400, $response->getStatusCode());
        $this->assertEquals('There are no files available for you to download. Please purchase rights to the images you tried to download, and try again.', json_decode($response->getBody(), true)['error']);
        CustomAsserts::assertEmailCount(0);
    }

    /**
     * @throws ExceptionAlias
     * @throws GuzzleException
     */
    public function testAdminUserDownloadAllOpen() {
        $zipFile = null;
        try {
            $cookieJar = CookieJar::fromArray([
                'hash' => '1d7505e7f434a7713e84ba399e937191'
            ], getenv('DB_HOST'));
            $response = $this->http->request('POST', 'api/download-selected-images.php', [
                'form_params' => [
                    'what' => 'all',
                    'album' => 997
                ],
                'cookies' => $cookieJar
            ]);
            $this->assertEquals(200, $response->getStatusCode());
            $zipPath = json_decode($response->getBody(), true)['file'];
            $zipFile = str_replace(' ', '-', basename($zipPath));

            $this->assertStringStartsWith('../tmp/sample-album-download-all', $zipPath);
            CustomAsserts::dashedTimeWithin(10, explode('.', explode(' ', $zipPath, 2)[1])[0]);
            system("wget -q 'http://" . getenv('DB_HOST') . ":90/$zipPath' -O $zipFile");
            $this->assertTrue(file_exists($zipFile));
            $za = new ZipArchive();
            $za->open($zipFile);
            $this->assertEquals(4, $za->numFiles);
            for ($i = 0; $i < $za->numFiles; $i++) {
                $stat = $za->statIndex($i);
                $this->assertEquals("file.$i.png", $stat['name']);
            }

            CustomAsserts::assertEmailCount(1);
            CustomAsserts::assertEmailMatches(
                'actions@saperstonestudios.com',
                'actions@saperstonestudios.com',
                'Someone Downloaded Something',
                'This is an automatically generated message from Saperstone Studios

Downloads have been made from the sample-album-download-all album at %s://%s/user/album.php?album=997

file.0.png
file.1.png
file.2.png
file.3.png

Name: Max Saperstone
Email: msaperst@gmail.com
Location: unknown (use %d.%d.%d.%d to manually lookup)
Browser: unknown unknown
Resolution: 
OS: unknown
Full UA: GuzzleHttp/7', "<html><body><p>This is an automatically generated message from Saperstone Studios</p><p>Downloads have been made from the <a href='%s://%s/user/album.php?album=997' target='_blank'>sample-album-download-all</a> album</p><p><ul><li>file.0.png</li><li>file.1.png</li><li>file.2.png</li><li>file.3.png</li></ul></p><br/><p><strong>Name</strong>: Max Saperstone<br/><strong>Email</strong>: <a href='mailto:msaperst@gmail.com'>msaperst@gmail.com</a><br/><strong>Location</strong>: unknown (use %d.%d.%d.%d to manually lookup)<br/><strong>Browser</strong>: unknown unknown<br/><strong>Resolution</strong>: <br/><strong>OS</strong>: unknown<br/><strong>Full UA</strong>: GuzzleHttp/7<br/></body></html>",
                'alternate-ci');
        } finally {
            unlink($zipFile);
        }
    }

    /**
     * @throws ExceptionAlias
     * @throws GuzzleException
     */
    public function testAdminUserDownloadFavoritesOpen() {
        $zipFile = null;
        try {
            $cookieJar = CookieJar::fromArray([
                'hash' => '1d7505e7f434a7713e84ba399e937191'
            ], getenv('DB_HOST'));
            $this->http->request('POST', 'api/set-favorite.php', [
                'form_params' => [
                    'album' => 997,
                    'image' => '0'
                ],
                'cookies' => $cookieJar
            ]);
            $this->http->request('POST', 'api/set-favorite.php', [
                'form_params' => [
                    'album' => 997,
                    'image' => '1'
                ],
                'cookies' => $cookieJar
            ]);
            $this->http->request('POST', 'api/set-favorite.php', [
                'form_params' => [
                    'album' => 997,
                    'image' => '2'
                ],
                'cookies' => $cookieJar
            ]);
            $response = $this->http->request('POST', 'api/download-selected-images.php', [
                'form_params' => [
                    'what' => 'favorites',
                    'album' => 997
                ],
                'cookies' => $cookieJar
            ]);
            $this->assertEquals(200, $response->getStatusCode());
            $zipPath = json_decode($response->getBody(), true)['file'];
            $zipFile = str_replace(' ', '-', basename($zipPath));

            $this->assertStringStartsWith('../tmp/sample-album-download-all', $zipPath);
            CustomAsserts::dashedTimeWithin(10, explode('.', explode(' ', $zipPath, 2)[1])[0]);
            system("wget -q 'http://" . getenv('DB_HOST') . ":90/$zipPath' -O $zipFile");
            $this->assertTrue(file_exists($zipFile));
            $za = new ZipArchive();
            $za->open($zipFile);
            $this->assertEquals(3, $za->numFiles);
            for ($i = 0; $i < $za->numFiles; $i++) {
                $stat = $za->statIndex($i);
                $this->assertEquals("file.$i.png", $stat['name']);
            }

            CustomAsserts::assertEmailCount(1);
            CustomAsserts::assertEmailMatches(
                'actions@saperstonestudios.com',
                'actions@saperstonestudios.com',
                'Someone Downloaded Something',
                'This is an automatically generated message from Saperstone Studios

Downloads have been made from the sample-album-download-all album at %s://%s/user/album.php?album=997

file.0.png
file.1.png
file.2.png

Name: Max Saperstone
Email: msaperst@gmail.com
Location: unknown (use %d.%d.%d.%d to manually lookup)
Browser: unknown unknown
Resolution: 
OS: unknown
Full UA: GuzzleHttp/7', "<html><body><p>This is an automatically generated message from Saperstone Studios</p><p>Downloads have been made from the <a href='%s://%s/user/album.php?album=997' target='_blank'>sample-album-download-all</a> album</p><p><ul><li>file.0.png</li><li>file.1.png</li><li>file.2.png</li></ul></p><br/><p><strong>Name</strong>: Max Saperstone<br/><strong>Email</strong>: <a href='mailto:msaperst@gmail.com'>msaperst@gmail.com</a><br/><strong>Location</strong>: unknown (use %d.%d.%d.%d to manually lookup)<br/><strong>Browser</strong>: unknown unknown<br/><strong>Resolution</strong>: <br/><strong>OS</strong>: unknown<br/><strong>Full UA</strong>: GuzzleHttp/7<br/></body></html>",
                'alternate-ci');
        } finally {
            unlink($zipFile);
        }
    }

    /**
     * @throws ExceptionAlias
     * @throws GuzzleException
     */
    public function testAdminUserDownloadSingleOpen() {
        $zipFile = null;
        try {
            $cookieJar = CookieJar::fromArray([
                'hash' => '1d7505e7f434a7713e84ba399e937191'
            ], getenv('DB_HOST'));
            $response = $this->http->request('POST', 'api/download-selected-images.php', [
                'form_params' => [
                    'what' => '1',
                    'album' => 997
                ],
                'cookies' => $cookieJar
            ]);
            $this->assertEquals(200, $response->getStatusCode());
            $zipPath = json_decode($response->getBody(), true)['file'];
            $zipFile = str_replace(' ', '-', basename($zipPath));

            $this->assertStringStartsWith('../tmp/sample-album-download-all', $zipPath);
            CustomAsserts::dashedTimeWithin(10, explode('.', explode(' ', $zipPath, 2)[1])[0]);
            system("wget -q 'http://" . getenv('DB_HOST') . ":90/$zipPath' -O $zipFile");
            $this->assertTrue(file_exists($zipFile));
            $za = new ZipArchive();
            $za->open($zipFile);
            $this->assertEquals(1, $za->numFiles);
            $this->assertEquals("file.1.png", $za->statIndex(0)['name']);

            CustomAsserts::assertEmailCount(1);
            CustomAsserts::assertEmailMatches(
                'actions@saperstonestudios.com',
                'actions@saperstonestudios.com',
                'Someone Downloaded Something',
                'This is an automatically generated message from Saperstone Studios

Downloads have been made from the sample-album-download-all album at %s://%s/user/album.php?album=997

file.1.png

Name: Max Saperstone
Email: msaperst@gmail.com
Location: unknown (use %d.%d.%d.%d to manually lookup)
Browser: unknown unknown
Resolution: 
OS: unknown
Full UA: GuzzleHttp/7', "<html><body><p>This is an automatically generated message from Saperstone Studios</p><p>Downloads have been made from the <a href='%s://%s/user/album.php?album=997' target='_blank'>sample-album-download-all</a> album</p><p><ul><li>file.1.png</li></ul></p><br/><p><strong>Name</strong>: Max Saperstone<br/><strong>Email</strong>: <a href='mailto:msaperst@gmail.com'>msaperst@gmail.com</a><br/><strong>Location</strong>: unknown (use %d.%d.%d.%d to manually lookup)<br/><strong>Browser</strong>: unknown unknown<br/><strong>Resolution</strong>: <br/><strong>OS</strong>: unknown<br/><strong>Full UA</strong>: GuzzleHttp/7<br/></body></html>",
                'alternate-ci');
        } finally {
            unlink($zipFile);
        }
    }

    /**
     * @throws ExceptionAlias
     * @throws GuzzleException
     */
    public function testAdminUserDownloadAllLimited() {
        $zipFile = null;
        try {
            $cookieJar = CookieJar::fromArray([
                'hash' => '1d7505e7f434a7713e84ba399e937191'
            ], getenv('DB_HOST'));
            $response = $this->http->request('POST', 'api/download-selected-images.php', [
                'form_params' => [
                    'what' => 'all',
                    'album' => 998
                ],
                'cookies' => $cookieJar
            ]);
            $this->assertEquals(200, $response->getStatusCode());
            $zipPath = json_decode($response->getBody(), true)['file'];
            $zipFile = str_replace(' ', '-', basename($zipPath));

            $this->assertStringStartsWith('../tmp/sample album download some', $zipPath);
            $zipPathParts = preg_split('/[\s.]+/', trim($zipPath), -1, PREG_SPLIT_NO_EMPTY);
            CustomAsserts::dashedTimeWithin(10, $zipPathParts[4] . " " . $zipPathParts[5]);
            system("wget -q 'http://" . getenv('DB_HOST') . ":90/$zipPath' -O $zipFile");
            $this->assertTrue(file_exists($zipFile));
            $za = new ZipArchive();
            $za->open($zipFile);
            $this->assertEquals(4, $za->numFiles);
            $this->assertEquals("file.0.png", $za->statIndex(0)['name']);
            $this->assertEquals("file.1.png", $za->statIndex(1)['name']);
            $this->assertEquals("file.2.png", $za->statIndex(2)['name']);
            $this->assertEquals("file.3.png", $za->statIndex(3)['name']);

            CustomAsserts::assertEmailCount(1);
            CustomAsserts::assertEmailMatches(
                'actions@saperstonestudios.com',
                'actions@saperstonestudios.com',
                'Someone Downloaded Something',
                'This is an automatically generated message from Saperstone Studios

Downloads have been made from the sample album download some album at %s://%s/user/album.php?album=998

file.0.png
file.1.png
file.2.png
file.3.png

Name: Max Saperstone
Email: msaperst@gmail.com
Location: unknown (use %d.%d.%d.%d to manually lookup)
Browser: unknown unknown
Resolution: 
OS: unknown
Full UA: GuzzleHttp/7', "<html><body><p>This is an automatically generated message from Saperstone Studios</p><p>Downloads have been made from the <a href='%s://%s/user/album.php?album=998' target='_blank'>sample album download some</a> album</p><p><ul><li>file.0.png</li><li>file.1.png</li><li>file.2.png</li><li>file.3.png</li></ul></p><br/><p><strong>Name</strong>: Max Saperstone<br/><strong>Email</strong>: <a href='mailto:msaperst@gmail.com'>msaperst@gmail.com</a><br/><strong>Location</strong>: unknown (use %d.%d.%d.%d to manually lookup)<br/><strong>Browser</strong>: unknown unknown<br/><strong>Resolution</strong>: <br/><strong>OS</strong>: unknown<br/><strong>Full UA</strong>: GuzzleHttp/7<br/></body></html>",
                'alternate-ci');
        } finally {
            unlink($zipFile);
        }
    }

    /**
     * @throws ExceptionAlias
     * @throws GuzzleException
     */
    public function testAdminUserDownloadFavoritesLimited() {
        $zipFile = null;
        try {
            $cookieJar = CookieJar::fromArray([
                'hash' => '1d7505e7f434a7713e84ba399e937191'
            ], getenv('DB_HOST'));
            $this->http->request('POST', 'api/set-favorite.php', [
                'form_params' => [
                    'album' => 998,
                    'image' => '0'
                ],
                'cookies' => $cookieJar
            ]);
            $this->http->request('POST', 'api/set-favorite.php', [
                'form_params' => [
                    'album' => 998,
                    'image' => '1'
                ],
                'cookies' => $cookieJar
            ]);
            $this->http->request('POST', 'api/set-favorite.php', [
                'form_params' => [
                    'album' => 998,
                    'image' => '2'
                ],
                'cookies' => $cookieJar
            ]);
            $response = $this->http->request('POST', 'api/download-selected-images.php', [
                'form_params' => [
                    'what' => 'favorites',
                    'album' => 998
                ],
                'cookies' => $cookieJar
            ]);
            $this->assertEquals(200, $response->getStatusCode());
            $zipPath = json_decode($response->getBody(), true)['file'];
            $zipFile = str_replace(' ', '-', basename($zipPath));

            $this->assertStringStartsWith('../tmp/sample album download some', $zipPath);
            $zipPathParts = preg_split('/[\s.]+/', trim($zipPath), -1, PREG_SPLIT_NO_EMPTY);
            CustomAsserts::dashedTimeWithin(10, $zipPathParts[4] . " " . $zipPathParts[5]);
            system("wget -q 'http://" . getenv('DB_HOST') . ":90/$zipPath' -O $zipFile");
            $this->assertTrue(file_exists($zipFile));
            $za = new ZipArchive();
            $za->open($zipFile);
            $this->assertEquals(3, $za->numFiles);
            $this->assertEquals("file.0.png", $za->statIndex(0)['name']);
            $this->assertEquals("file.1.png", $za->statIndex(1)['name']);
            $this->assertEquals("file.2.png", $za->statIndex(2)['name']);

            CustomAsserts::assertEmailCount(1);
            CustomAsserts::assertEmailMatches(
                'actions@saperstonestudios.com',
                'actions@saperstonestudios.com',
                'Someone Downloaded Something',
                'This is an automatically generated message from Saperstone Studios

Downloads have been made from the sample album download some album at %s://%s/user/album.php?album=998

file.0.png
file.1.png
file.2.png

Name: Max Saperstone
Email: msaperst@gmail.com
Location: unknown (use %d.%d.%d.%d to manually lookup)
Browser: unknown unknown
Resolution: 
OS: unknown
Full UA: GuzzleHttp/7', "<html><body><p>This is an automatically generated message from Saperstone Studios</p><p>Downloads have been made from the <a href='%s://%s/user/album.php?album=998' target='_blank'>sample album download some</a> album</p><p><ul><li>file.0.png</li><li>file.1.png</li><li>file.2.png</li></ul></p><br/><p><strong>Name</strong>: Max Saperstone<br/><strong>Email</strong>: <a href='mailto:msaperst@gmail.com'>msaperst@gmail.com</a><br/><strong>Location</strong>: unknown (use %d.%d.%d.%d to manually lookup)<br/><strong>Browser</strong>: unknown unknown<br/><strong>Resolution</strong>: <br/><strong>OS</strong>: unknown<br/><strong>Full UA</strong>: GuzzleHttp/7<br/></body></html>",
                'alternate-ci');
        } finally {
            unlink($zipFile);
        }
    }

    /**
     * @throws ExceptionAlias
     * @throws GuzzleException
     */
    public function testAdminUserDownloadSingleGoodLimited() {
        $zipFile = null;
        try {
            $cookieJar = CookieJar::fromArray([
                'hash' => '1d7505e7f434a7713e84ba399e937191'
            ], getenv('DB_HOST'));
            $response = $this->http->request('POST', 'api/download-selected-images.php', [
                'form_params' => [
                    'what' => '2',
                    'album' => 998
                ],
                'cookies' => $cookieJar
            ]);
            $this->assertEquals(200, $response->getStatusCode());
            $zipPath = json_decode($response->getBody(), true)['file'];
            $zipFile = str_replace(' ', '-', basename($zipPath));

            $this->assertStringStartsWith('../tmp/sample album download some', $zipPath);
            $zipPathParts = preg_split('/[\s.]+/', trim($zipPath), -1, PREG_SPLIT_NO_EMPTY);
            CustomAsserts::dashedTimeWithin(10, $zipPathParts[4] . " " . $zipPathParts[5]);
            system("wget -q 'http://" . getenv('DB_HOST') . ":90/$zipPath' -O $zipFile");
            $this->assertTrue(file_exists($zipFile));
            $za = new ZipArchive();
            $za->open($zipFile);
            $this->assertEquals(1, $za->numFiles);
            $this->assertEquals("file.2.png", $za->statIndex(0)['name']);

            CustomAsserts::assertEmailCount(1);
            CustomAsserts::assertEmailMatches(
                'actions@saperstonestudios.com',
                'actions@saperstonestudios.com',
                'Someone Downloaded Something',
                'This is an automatically generated message from Saperstone Studios

Downloads have been made from the sample album download some album at %s://%s/user/album.php?album=998

file.2.png

Name: Max Saperstone
Email: msaperst@gmail.com
Location: unknown (use %d.%d.%d.%d to manually lookup)
Browser: unknown unknown
Resolution: 
OS: unknown
Full UA: GuzzleHttp/7', "<html><body><p>This is an automatically generated message from Saperstone Studios</p><p>Downloads have been made from the <a href='%s://%s/user/album.php?album=998' target='_blank'>sample album download some</a> album</p><p><ul><li>file.2.png</li></ul></p><br/><p><strong>Name</strong>: Max Saperstone<br/><strong>Email</strong>: <a href='mailto:msaperst@gmail.com'>msaperst@gmail.com</a><br/><strong>Location</strong>: unknown (use %d.%d.%d.%d to manually lookup)<br/><strong>Browser</strong>: unknown unknown<br/><strong>Resolution</strong>: <br/><strong>OS</strong>: unknown<br/><strong>Full UA</strong>: GuzzleHttp/7<br/></body></html>",
                'alternate-ci');
        } finally {
            unlink($zipFile);
        }
    }

    /**
     * @throws ExceptionAlias
     * @throws GuzzleException
     */
    public function testAdminUserDownloadSingleGoodOtherLimited() {
        $zipFile = null;
        try {
            $cookieJar = CookieJar::fromArray([
                'hash' => '1d7505e7f434a7713e84ba399e937191'
            ], getenv('DB_HOST'));
            $response = $this->http->request('POST', 'api/download-selected-images.php', [
                'form_params' => [
                    'what' => '1',
                    'album' => 998
                ],
                'cookies' => $cookieJar
            ]);
            $this->assertEquals(200, $response->getStatusCode());
            $zipPath = json_decode($response->getBody(), true)['file'];
            $zipFile = str_replace(' ', '-', basename($zipPath));

            $this->assertStringStartsWith('../tmp/sample album download some', $zipPath);
            $zipPathParts = preg_split('/[\s.]+/', trim($zipPath), -1, PREG_SPLIT_NO_EMPTY);
            CustomAsserts::dashedTimeWithin(10, $zipPathParts[4] . " " . $zipPathParts[5]);
            system("wget -q 'http://" . getenv('DB_HOST') . ":90/$zipPath' -O $zipFile");
            $this->assertTrue(file_exists($zipFile));
            $za = new ZipArchive();
            $za->open($zipFile);
            $this->assertEquals(1, $za->numFiles);
            $this->assertEquals("file.1.png", $za->statIndex(0)['name']);

            CustomAsserts::assertEmailCount(1);
            CustomAsserts::assertEmailMatches(
                'actions@saperstonestudios.com',
                'actions@saperstonestudios.com',
                'Someone Downloaded Something',
                'This is an automatically generated message from Saperstone Studios

Downloads have been made from the sample album download some album at %s://%s/user/album.php?album=998

file.1.png

Name: Max Saperstone
Email: msaperst@gmail.com
Location: unknown (use %d.%d.%d.%d to manually lookup)
Browser: unknown unknown
Resolution: 
OS: unknown
Full UA: GuzzleHttp/7', "<html><body><p>This is an automatically generated message from Saperstone Studios</p><p>Downloads have been made from the <a href='%s://%s/user/album.php?album=998' target='_blank'>sample album download some</a> album</p><p><ul><li>file.1.png</li></ul></p><br/><p><strong>Name</strong>: Max Saperstone<br/><strong>Email</strong>: <a href='mailto:msaperst@gmail.com'>msaperst@gmail.com</a><br/><strong>Location</strong>: unknown (use %d.%d.%d.%d to manually lookup)<br/><strong>Browser</strong>: unknown unknown<br/><strong>Resolution</strong>: <br/><strong>OS</strong>: unknown<br/><strong>Full UA</strong>: GuzzleHttp/7<br/></body></html>",
                'alternate-ci');
        } finally {
            unlink($zipFile);
        }
    }

    /**
     * @throws GuzzleException
     */
    public function testAdminUserDownloadSingleBadLimited() {
        $cookieJar = CookieJar::fromArray([
            'hash' => '1d7505e7f434a7713e84ba399e937191'
        ], getenv('DB_HOST'));
        $response = $this->http->request('POST', 'api/download-selected-images.php', [
            'form_params' => [
                'what' => '4',
                'album' => 998
            ],
            'cookies' => $cookieJar
        ]);
        $this->assertEquals(500, $response->getStatusCode());
        $this->assertEquals("No files exist for you to download. Please <a class='gen' target='_blank' href='mailto:admin@saperstonestudios.com'>contact our System Administrators</a>.", json_decode($response->getBody(), true)['error']);
        CustomAsserts::assertEmailCount(0);
    }

    /**
     * @throws ExceptionAlias
     * @throws GuzzleException
     */
    public function testAdminUserDownloadAllClosed() {
        $zipFile = null;
        try {
            $cookieJar = CookieJar::fromArray([
                'hash' => '1d7505e7f434a7713e84ba399e937191'
            ], getenv('DB_HOST'));
            $response = $this->http->request('POST', 'api/download-selected-images.php', [
                'form_params' => [
                    'what' => 'all',
                    'album' => 999
                ],
                'cookies' => $cookieJar
            ]);
            $this->assertEquals(200, $response->getStatusCode());
            $zipPath = json_decode($response->getBody(), true)['file'];
            $zipFile = str_replace(' ', '-', basename($zipPath));

            $this->assertStringStartsWith('../tmp/sample-album-no-access', $zipPath);
            CustomAsserts::dashedTimeWithin(10, explode('.', explode(' ', $zipPath, 2)[1])[0]);
            system("wget -q 'http://" . getenv('DB_HOST') . ":90/$zipPath' -O $zipFile");
            $this->assertTrue(file_exists($zipFile));
            $za = new ZipArchive();
            $za->open($zipFile);
            $this->assertEquals(4, $za->numFiles);
            for ($i = 0; $i < $za->numFiles; $i++) {
                $stat = $za->statIndex($i);
                $this->assertEquals("file.$i.png", $stat['name']);
            }

            CustomAsserts::assertEmailCount(1);
            CustomAsserts::assertEmailMatches(
                'actions@saperstonestudios.com',
                'actions@saperstonestudios.com',
                'Someone Downloaded Something',
                'This is an automatically generated message from Saperstone Studios

Downloads have been made from the sample-album-no-access album at %s://%s/user/album.php?album=999

file.0.png
file.1.png
file.2.png
file.3.png

Name: Max Saperstone
Email: msaperst@gmail.com
Location: unknown (use %d.%d.%d.%d to manually lookup)
Browser: unknown unknown
Resolution: 
OS: unknown
Full UA: GuzzleHttp/7', "<html><body><p>This is an automatically generated message from Saperstone Studios</p><p>Downloads have been made from the <a href='%s://%s/user/album.php?album=999' target='_blank'>sample-album-no-access</a> album</p><p><ul><li>file.0.png</li><li>file.1.png</li><li>file.2.png</li><li>file.3.png</li></ul></p><br/><p><strong>Name</strong>: Max Saperstone<br/><strong>Email</strong>: <a href='mailto:msaperst@gmail.com'>msaperst@gmail.com</a><br/><strong>Location</strong>: unknown (use %d.%d.%d.%d to manually lookup)<br/><strong>Browser</strong>: unknown unknown<br/><strong>Resolution</strong>: <br/><strong>OS</strong>: unknown<br/><strong>Full UA</strong>: GuzzleHttp/7<br/></body></html>",
                'alternate-ci');
        } finally {
            unlink($zipFile);
        }
    }

    /**
     * @throws ExceptionAlias
     * @throws GuzzleException
     */
    public function testAdminUserDownloadFavoritesClosed() {
        $zipFile = null;
        try {
            $cookieJar = CookieJar::fromArray([
                'hash' => '1d7505e7f434a7713e84ba399e937191'
            ], getenv('DB_HOST'));
            $this->http->request('POST', 'api/set-favorite.php', [
                'form_params' => [
                    'album' => 999,
                    'image' => '0'
                ],
                'cookies' => $cookieJar
            ]);
            $this->http->request('POST', 'api/set-favorite.php', [
                'form_params' => [
                    'album' => 999,
                    'image' => '1'
                ],
                'cookies' => $cookieJar
            ]);
            $this->http->request('POST', 'api/set-favorite.php', [
                'form_params' => [
                    'album' => 999,
                    'image' => '2'
                ],
                'cookies' => $cookieJar
            ]);
            $response = $this->http->request('POST', 'api/download-selected-images.php', [
                'form_params' => [
                    'what' => 'favorites',
                    'album' => 999
                ],
                'cookies' => $cookieJar
            ]);
            $this->assertEquals(200, $response->getStatusCode());
            $zipPath = json_decode($response->getBody(), true)['file'];
            $zipFile = str_replace(' ', '-', basename($zipPath));

            $this->assertStringStartsWith('../tmp/sample-album-no-access', $zipPath);
            CustomAsserts::dashedTimeWithin(10, explode('.', explode(' ', $zipPath, 2)[1])[0]);
            system("wget -q 'http://" . getenv('DB_HOST') . ":90/$zipPath' -O $zipFile");
            $this->assertTrue(file_exists($zipFile));
            $za = new ZipArchive();
            $za->open($zipFile);
            $this->assertEquals(3, $za->numFiles);
            $this->assertEquals("file.0.png", $za->statIndex(0)['name']);
            $this->assertEquals("file.1.png", $za->statIndex(1)['name']);
            $this->assertEquals("file.2.png", $za->statIndex(2)['name']);

            CustomAsserts::assertEmailCount(1);
            CustomAsserts::assertEmailMatches(
                'actions@saperstonestudios.com',
                'actions@saperstonestudios.com',
                'Someone Downloaded Something',
                'This is an automatically generated message from Saperstone Studios

Downloads have been made from the sample-album-no-access album at %s://%s/user/album.php?album=999

file.0.png
file.1.png
file.2.png

Name: Max Saperstone
Email: msaperst@gmail.com
Location: unknown (use %d.%d.%d.%d to manually lookup)
Browser: unknown unknown
Resolution: 
OS: unknown
Full UA: GuzzleHttp/7', "<html><body><p>This is an automatically generated message from Saperstone Studios</p><p>Downloads have been made from the <a href='%s://%s/user/album.php?album=999' target='_blank'>sample-album-no-access</a> album</p><p><ul><li>file.0.png</li><li>file.1.png</li><li>file.2.png</li></ul></p><br/><p><strong>Name</strong>: Max Saperstone<br/><strong>Email</strong>: <a href='mailto:msaperst@gmail.com'>msaperst@gmail.com</a><br/><strong>Location</strong>: unknown (use %d.%d.%d.%d to manually lookup)<br/><strong>Browser</strong>: unknown unknown<br/><strong>Resolution</strong>: <br/><strong>OS</strong>: unknown<br/><strong>Full UA</strong>: GuzzleHttp/7<br/></body></html>",
                'alternate-ci');
        } finally {
            unlink($zipFile);
        }
    }

    /**
     * @throws ExceptionAlias
     * @throws GuzzleException
     */
    public function testAdminUserDownloadSingleClosed() {
        $zipFile = null;
        try {
            $cookieJar = CookieJar::fromArray([
                'hash' => '1d7505e7f434a7713e84ba399e937191'
            ], getenv('DB_HOST'));
            $response = $this->http->request('POST', 'api/download-selected-images.php', [
                'form_params' => [
                    'what' => '1',
                    'album' => 999
                ],
                'cookies' => $cookieJar
            ]);
            $this->assertEquals(200, $response->getStatusCode());
            $zipPath = json_decode($response->getBody(), true)['file'];
            $zipFile = str_replace(' ', '-', basename($zipPath));

            $this->assertStringStartsWith('../tmp/sample-album-no-access', $zipPath);
            CustomAsserts::dashedTimeWithin(10, explode('.', explode(' ', $zipPath, 2)[1])[0]);
            system("wget -q 'http://" . getenv('DB_HOST') . ":90/$zipPath' -O $zipFile");
            $this->assertTrue(file_exists($zipFile));
            $za = new ZipArchive();
            $za->open($zipFile);
            $this->assertEquals(1, $za->numFiles);
            $this->assertEquals("file.1.png", $za->statIndex(0)['name']);

            CustomAsserts::assertEmailCount(1);
            CustomAsserts::assertEmailMatches(
                'actions@saperstonestudios.com',
                'actions@saperstonestudios.com',
                'Someone Downloaded Something',
                'This is an automatically generated message from Saperstone Studios

Downloads have been made from the sample-album-no-access album at %s://%s/user/album.php?album=999

file.1.png

Name: Max Saperstone
Email: msaperst@gmail.com
Location: unknown (use %d.%d.%d.%d to manually lookup)
Browser: unknown unknown
Resolution: 
OS: unknown
Full UA: GuzzleHttp/7', "<html><body><p>This is an automatically generated message from Saperstone Studios</p><p>Downloads have been made from the <a href='%s://%s/user/album.php?album=999' target='_blank'>sample-album-no-access</a> album</p><p><ul><li>file.1.png</li></ul></p><br/><p><strong>Name</strong>: Max Saperstone<br/><strong>Email</strong>: <a href='mailto:msaperst@gmail.com'>msaperst@gmail.com</a><br/><strong>Location</strong>: unknown (use %d.%d.%d.%d to manually lookup)<br/><strong>Browser</strong>: unknown unknown<br/><strong>Resolution</strong>: <br/><strong>OS</strong>: unknown<br/><strong>Full UA</strong>: GuzzleHttp/7<br/></body></html>",
                'alternate-ci');
        } finally {
            unlink($zipFile);
        }
    }

    /**
     * @throws ExceptionAlias
     * @throws GuzzleException
     */
    public function testFileDeletedAfter() {
        $cookieJar = CookieJar::fromArray([
            'hash' => '1d7505e7f434a7713e84ba399e937191'
        ], getenv('DB_HOST'));
        $response = $this->http->request('POST', 'api/download-selected-images.php', [
            'form_params' => [
                'what' => '1',
                'album' => 999
            ],
            'cookies' => $cookieJar
        ]);
        $this->assertEquals(200, $response->getStatusCode());
        $zipFile = json_decode($response->getBody(), true)['file'];
        $absoluteZipPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . str_replace('../', '', $zipFile);

        $this->assertTrue(
            file_exists($absoluteZipPath),
            "Expected the ZIP file to exist at: $absoluteZipPath"
        );
        sleep(70);
        $this->assertFalse(
            file_exists($absoluteZipPath),
            "Expected the ZIP file to be deleted from disk, but it still exists at: $absoluteZipPath"
        );
    }

    /**
     * @throws ExceptionAlias
     * @throws GuzzleException
     */
    public function testFileWithSpaceDeletedAfter() {
        $cookieJar = CookieJar::fromArray([
            'hash' => '1d7505e7f434a7713e84ba399e937191'
        ], getenv('DB_HOST'));
        $response = $this->http->request('POST', 'api/download-selected-images.php', [
            'form_params' => [
                'what' => '1',
                'album' => 998
            ],
            'cookies' => $cookieJar
        ]);
        $this->assertEquals(200, $response->getStatusCode());
        $zipFile = json_decode($response->getBody(), true)['file'];
        $absoluteZipPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . str_replace('../', '', $zipFile);

        $this->assertTrue(
            file_exists($absoluteZipPath),
            "Expected the ZIP file to exist at: $absoluteZipPath"
        );
        sleep(70);
        $this->assertFalse(
            file_exists($absoluteZipPath),
            "Expected the ZIP file to be deleted from disk, but it still exists at: $absoluteZipPath"
        );
    }
}