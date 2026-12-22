#!/bin/sh
# Builds FFmpeg and ImageMagick with only what Lossless and Found uses, from Alpine's sources and
# patches, into /out. Alpine's own packages would bring in GPL libraries (x264, x265, fftw...), which
# may not be loaded into PHP, and a lot of video code nothing here needs.
# FFmpeg made this way is LGPL 2.1 or later: don't add --enable-gpl, --enable-version3 or --enable-nonfree.
set -eu
here=$(dirname "$0"); jobs=$(nproc)
get() {   # <package>: its patched source, in /build/<package>/src
  sh "$here/aports.sh" recipe "$(sh "$here/aports.sh" commit "$1")" "$2" "/build/$1"
  sh "$here/aports.sh" fetch "/build/$1"
  (cd "/build/$1"; abuild -F unpack; abuild -F prepare)
}
list() { tr -s ' \n' ',,' | sed 's/^,//; s/,$//'; }

ffmpeg() {
  get ffmpeg ffmpeg; cd /build/ffmpeg/src/ffmpeg-*/
  # Every sound format FFmpeg can read itself, and the two kinds of picture found inside music files.
  audio=$(sed -n '/\/\* audio codecs \*\//,/\/\* subtitles \*\//s/^extern const FFCodec ff_\(.*\)_decoder;.*/\1/p' libavcodec/allcodecs.c | list)
  [ "$(echo "$audio" | tr ',' '\n' | wc -l)" -gt 100 ] || { echo "FFmpeg's list of audio decoders has moved" >&2; exit 1; }
  # The demuxers are those of src/Media/Ffmpeg.php (mpeg is called mpegps here).
  ./configure --prefix=/usr --disable-everything --disable-autodetect --disable-doc --disable-debug --disable-network \
    --disable-avdevice --disable-ffplay --enable-zlib --enable-libmp3lame --enable-libopus \
    --enable-protocol=file,pipe --enable-decoder="$audio,mjpeg,png" \
    --enable-demuxer=flac,mp3,mov,aac,loas,wav,w64,ogg,aiff,asf,ape,mpc,mpc8,wv,dsf,iff,dts,dtshd,ac3,eac3,tta,tak,au,mpegps,mpegts,avi,matroska \
    --enable-parser=aac,aac_latm,ac3,adx,cook,dca,flac,gsm,mjpeg,mlp,mpegaudio,opus,png,sipr,tak,vorbis,xma \
    --enable-encoder=libmp3lame,libopus,aac,flac,pcm_s16le --enable-muxer=mp3,ogg,adts,flac,wav,null \
    --enable-filter=aresample,aformat,anull,atrim,volume
  make -j"$jobs"; make DESTDIR=/out install-progs
}

imagemagick() {
  get imagemagick imagemagick; cd /build/imagemagick/src/ImageMagick-*/
  ./configure --prefix=/usr --sysconfdir=/etc --disable-static --enable-hdri --with-quantum-depth=16 --disable-openmp --disable-docs \
    --without-modules --without-magick-plus-plus --without-perl --without-x --without-utilities --without-bzlib --without-djvu --without-dps \
    --without-fftw --without-flif --without-fontconfig --without-freetype --without-gslib --without-gvc --without-heic --without-jbig --without-jxl \
    --without-lqr --without-lzma --without-openexr --without-openjp2 --without-pango --without-raqm --without-raw --without-rsvg --without-tiff \
    --without-uhdr --without-wmf --without-xml --without-zip --without-zstd --with-jpeg --with-png --with-webp --with-lcms --with-zlib
  make -j"$jobs"; make install; make DESTDIR=/out install
  rm -rf /out/usr/include /out/usr/lib/pkgconfig /out/usr/lib/*.la /out/usr/share/doc /out/usr/share/man
  get php85-pecl-imagick php85-pecl-imagick; cd /build/php85-pecl-imagick/src/imagick-*/
  phpize85; ./configure --with-php-config=/usr/bin/php-config85; make -j"$jobs"
  install -Dm755 modules/imagick.so /out/usr/lib/php85/modules/imagick.so
  install -d /out/etc/php85/conf.d; echo extension=imagick > /out/etc/php85/conf.d/imagick.ini
}
"$1"
# For the source image: what this was built from, in the form of Alpine's list of packages.
mkdir -p /out/usr/share/laf-built
for r in /build/*/; do n=$(basename "$r"); (set +eu; . "$r/APKBUILD" >/dev/null 2>&1; printf 'P:%s\nV:%s-r%s\nL:%s\nU:%s\no:%s\nc:%s\n\n' "$n" "$pkgver" "$pkgrel" "$license" "$url" "$n" "$(sh "$here/aports.sh" commit "$n")") > "/out/usr/share/laf-built/$n"; done
