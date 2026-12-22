<?php
declare(strict_types=1);

namespace Laf\Api;

use Laf\Http\Response;
use Laf\Media\MediaException;

/**
 * Subsonic REST API 1.16.1 + OpenSubsonic, under /rest/.
 * App.php routes /rest/* here, outside the web session gate.
 */
final class Subsonic
{
    /** method => [class, function]. Every 1.16.1 endpoint is listed. */
    private const ROUTES = [
        // System
        'ping' => [System::class, 'ping'],
        'getLicense' => [System::class, 'license'],
        'getOpenSubsonicExtensions' => [System::class, 'extensions'],
        'getScanStatus' => [System::class, 'scanStatus'],
        'startScan' => [System::class, 'startScan'],
        'getUser' => [System::class, 'user'],
        'getUsers' => [System::class, 'users'],
        'createUser' => [System::class, 'accountWrite'],
        'updateUser' => [System::class, 'accountWrite'],
        'deleteUser' => [System::class, 'accountWrite'],
        'changePassword' => [System::class, 'accountWrite'],
        // Browsing
        'getMusicFolders' => [Browse::class, 'musicFolders'],
        'getIndexes' => [Browse::class, 'indexes'],
        'getMusicDirectory' => [Browse::class, 'directory'],
        'getGenres' => [Browse::class, 'genres'],
        'getArtists' => [Browse::class, 'artists'],
        'getArtist' => [Browse::class, 'artist'],
        'getAlbum' => [Browse::class, 'album'],
        'getSong' => [Browse::class, 'song'],
        'getArtistInfo' => [Browse::class, 'artistInfo'],
        'getArtistInfo2' => [Browse::class, 'artistInfo2'],
        'getAlbumInfo' => [Browse::class, 'albumInfo'],
        'getAlbumInfo2' => [Browse::class, 'albumInfo'],
        'getSimilarSongs' => [Browse::class, 'similar'],
        'getSimilarSongs2' => [Browse::class, 'similar2'],
        'getTopSongs' => [Browse::class, 'topSongs'],
        // Lists and search
        'getAlbumList' => [Lists::class, 'albumList'],
        'getAlbumList2' => [Lists::class, 'albumList2'],
        'getRandomSongs' => [Lists::class, 'randomSongs'],
        'getSongsByGenre' => [Lists::class, 'songsByGenre'],
        'getNowPlaying' => [Lists::class, 'nowPlaying'],
        'getStarred' => [Lists::class, 'starred'],
        'getStarred2' => [Lists::class, 'starred2'],
        'search' => [Lists::class, 'search1'],
        'search2' => [Lists::class, 'search2'],
        'search3' => [Lists::class, 'search3'],
        // Playlists
        'getPlaylists' => [Social::class, 'playlists'],
        'getPlaylist' => [Social::class, 'playlist'],
        'createPlaylist' => [Social::class, 'createPlaylist'],
        'updatePlaylist' => [Social::class, 'updatePlaylist'],
        'deletePlaylist' => [Social::class, 'deletePlaylist'],
        // Annotation
        'star' => [Social::class, 'star'],
        'unstar' => [Social::class, 'unstar'],
        'setRating' => [Social::class, 'setRating'],
        'scrobble' => [Social::class, 'scrobble'],
        // Bookmarks and play queue
        'getBookmarks' => [Social::class, 'bookmarks'],
        'createBookmark' => [Social::class, 'createBookmark'],
        'deleteBookmark' => [Social::class, 'deleteBookmark'],
        'getPlayQueue' => [Social::class, 'playQueue'],
        'savePlayQueue' => [Social::class, 'savePlayQueue'],
        // Media (stream, download and getCoverArt return Responses, not payloads)
        'stream' => [MediaApi::class, 'stream'],
        'download' => [MediaApi::class, 'download'],
        'getCoverArt' => [MediaApi::class, 'coverArt'],
        'hls' => [MediaApi::class, 'hls'],
        'getCaptions' => [MediaApi::class, 'notFound'],
        'getLyrics' => [MediaApi::class, 'lyrics'],
        'getLyricsBySongId' => [MediaApi::class, 'lyricsBySongId'],
        'getAvatar' => [MediaApi::class, 'notFound'],
        // Out of scope: empty reads, refused writes
        'getPodcasts' => [System::class, 'empty'],
        'getNewestPodcasts' => [System::class, 'empty'],
        'getPodcastEpisode' => [MediaApi::class, 'notFound'],
        'refreshPodcasts' => [System::class, 'refuse'],
        'createPodcastChannel' => [System::class, 'refuse'],
        'deletePodcastChannel' => [System::class, 'refuse'],
        'deletePodcastEpisode' => [System::class, 'refuse'],
        'downloadPodcastEpisode' => [System::class, 'refuse'],
        'getInternetRadioStations' => [System::class, 'empty'],
        'createInternetRadioStation' => [System::class, 'refuse'],
        'updateInternetRadioStation' => [System::class, 'refuse'],
        'deleteInternetRadioStation' => [System::class, 'refuse'],
        'getVideos' => [System::class, 'empty'],
        'getVideoInfo' => [MediaApi::class, 'notFound'],
        'jukeboxControl' => [System::class, 'refuse'],
        'getChatMessages' => [System::class, 'empty'],
        'addChatMessage' => [System::class, 'refuse'],
        'getShares' => [System::class, 'empty'],
        'createShare' => [System::class, 'refuse'],
        'updateShare' => [System::class, 'refuse'],
        'deleteShare' => [System::class, 'refuse'],
    ];

    /** Calls that need no credentials (OpenSubsonic: extensions must be discoverable first). */
    private const NO_AUTH = ['getOpenSubsonicExtensions'];

    public static function handle(string $method, string $httpMethod): Response
    {
        $req = new Request();
        $name = preg_replace('/\.view$/', '', trim($method, '/')) ?? '';
        try {
            if ($httpMethod !== 'GET' && $httpMethod !== 'POST' && $httpMethod !== 'HEAD') {
                throw new ApiError(ApiError::GENERIC, 'Method not allowed', 405);
            }
            $route = self::ROUTES[$name] ?? null;
            if ($route === null) {
                throw new ApiError(ApiError::NOT_FOUND, 'Unknown method: ' . mb_substr($name, 0, 60), 404);
            }
            if (in_array($name, self::NO_AUTH, true)) {
                Lib::$user = [];
            } elseif ($name === 'getCoverArt' && $req->has('sig') && !$req->has('u') && !$req->has('apiKey')) {
                return MediaApi::signedCover($req);   // image URLs handed out by get*Info
            } else {
                Lib::init(Auth::authenticate($req));
            }
            $out = ($route[0] . '::' . $route[1])($req, $name);
            return $out instanceof Response ? $out : Output::ok($out, $req);
        } catch (ApiError $e) {
            return Output::error($e->subsonicCode, $e->getMessage(), $req, $e->httpStatus);
        } catch (MediaException $e) {
            return Output::error($e->subsonicCode, $e->getMessage(), $req, $e->httpStatus === 429 ? 429 : 200);
        } catch (\Throwable $e) {
            error_log('laf api ' . $name . ': ' . $e);
            return Output::error(ApiError::GENERIC, 'Internal error', $req, 500);
        }
    }
}
