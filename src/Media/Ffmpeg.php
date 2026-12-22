<?php
declare(strict_types=1);

namespace Laf\Media;

final class Ffmpeg
{
    /**
     * Goes before -i, for ffmpeg and ffprobe alike. ffmpeg picks the format from a file's contents, so
     * without this a text playlist named .flac makes it open whatever files the playlist lists.
     * One demuxer (or more) for each suffix in Scan\Walker, plus what real files turn
     * out to be (DTS in MPEG, an AVI named .mp3). Every one is self-contained; never add one that reads other files
     * (concat, hls, dash, sdp, image2, ...).
     */
    public const SAFE_INPUT = [
        '-format_whitelist', 'flac,mp3,mov,aac,loas,wav,w64,ogg,aiff,asf,ape,mpc,mpc8,wv,dsf,iff,dts,dtshd,ac3,eac3,tta,tak,au,mpeg,mpegts,avi,matroska',
        '-protocol_whitelist', 'file,pipe',
    ];
}
