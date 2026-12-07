<?php

namespace NickDeKruijk\ImageResize;

use App\Http\Controllers\Controller;
use App;

class ResizeController extends Controller
{
    private static function error($message = 'Undefined error')
    {
        if (App::runningInConsole() && !App::runningUnitTests()) {
            dd($message);
        } elseif (config('app.debug')) {
            throw new \Exception($message);
        } else {
            abort(404);
        }
    }

    private static function path($append = null)
    {
        return public_path(rtrim(config('imageresize.route'), '/') . ($append ? '/' . $append : ''));
    }

    public static function delete($template = null)
    {
        if ($template && !config('imageresize.templates.' . $template)) {
            self::error('Template ' . $template . ' not found');
        }

        if ($template) {
            self::deleteDir(self::path($template));
        } else {
            foreach (config('imageresize.templates') as $template => $array) {
                self::deleteDir(self::path($template));
            }
        }
    }

    private static function deleteDir($dir)
    {
        if (!file_exists($dir) || !is_dir($dir)) return false;
        $h = opendir($dir);
        while ($f = readdir($h)) {
            if ($f[0] != '.')
                if (is_dir($dir . '/' . $f))
                    self::deleteDir($dir . '/' . $f);
                else {
                    echo 'Deleting ' . $dir . '/' . $f . chr(10);
                    unlink($dir . '/' . $f);
                }
        }
        echo 'Deleting dir ' . $dir . chr(10);
        rmdir($dir);
        closedir($h);
    }

    private function makepath($target)
    {
        $dir = explode('/', $target);
        array_pop($dir);
        $p = '';
        foreach ($dir as $d) {
            $p .= $d . '/';
            if (!file_exists($p)) {
                mkdir($p) or $this->error('Unable to create ' . $p);
            }
            if (!is_dir($p)) {
                $this->error('Not a directory: ' . $p);
            }
        }
        if (!is_writable($p)) {
            $this->error('Not writable: ' . $p);
        }
    }

    public function resize($template, $original, $target)
    {
        $originalSize = @getimagesize($original) or $this->error($original . ' is not a valid image');
        $type = $originalSize['mime'];
        $originalWidth = $originalSize[0];
        $originalHeight = $originalSize[1];

        # Create new GD instance based on image type
        if ($type == 'image/gif') {
            $image_a = @imagecreatefromgif($original) or $this->error('Invalid ' . $type);
        } elseif ($type == 'image/png') {
            $image_a = @imagecreatefrompng($original) or $this->error('Invalid ' . $type);
        } elseif ($type == 'image/webp') {
            $image_a = @imagecreatefromwebp($original) or $this->error('Invalid ' . $type);
        } else {
            $image_a = @imagecreatefromjpeg($original) or $this->error('Invalid ' . $type);
        }

        // Rotate image if exif orientation is set
        if (function_exists('exif_read_data')) {
            $exif = @exif_read_data($original);
            if ($exif && isset($exif['Orientation'])) {
                $orientation = $exif['Orientation'];
                if ($orientation != 1) {
                    $deg = [3 => 180, 6 => 270, 8 => 90][$orientation] ?? 0;
                    if ($deg) {
                        $image_a = imagerotate($image_a, $deg, 0);
                        $originalWidth = imagesx($image_a);
                        $originalHeight = imagesy($image_a);
                    }
                }
            }
        }

        if ($template['type'] == 'crop') {
            $targetWidth = $template['width'];
            $targetHeight = $originalHeight * $targetWidth / $originalWidth;
            if ($targetHeight < $template['height']) {
                $targetHeight = $template['height'];
                $targetWidth = $originalWidth * $targetHeight / $originalHeight;
            }
            $dst_img = imagecreatetruecolor($targetWidth, $targetHeight);
            imagealphablending($dst_img, false);
            imagesavealpha($dst_img, true);
            imagecopyresampled($dst_img, $image_a, 0, 0, 0, 0, $targetWidth, $targetHeight, imagesx($image_a), imagesy($image_a));
            $image_p = imagecreatetruecolor($template['width'], $template['height']);
            imagealphablending($image_p, false);
            imagesavealpha($image_p, true);
            imagecopy($image_p, $dst_img, 0, 0, round((imagesx($dst_img) - $template['width']) / 2), round((imagesy($dst_img) - $template['height']) / 2), $template['width'], $template['height']);
        } elseif ($template['type'] == 'fit') {
            $ratio_orig = $originalWidth / $originalHeight;
            if ($template['width'] / $template['height'] > $ratio_orig) {
                $template['width'] = $template['height'] * $ratio_orig;
            } else {
                $template['height'] = $template['width'] / $ratio_orig;
            }
            if (($template['width'] > $originalWidth || $template['height'] > $originalHeight) && (!isset($template['upscale']) || $template['upscale'] === false)) {
                # Don't upscale image just copy it
                $image_p = imagecreatetruecolor($originalWidth, $originalHeight);
                imagecopy($image_p, $image_a, 0, 0, 0, 0, $originalWidth, $originalHeight);
            } else {
                $image_p = imagecreatetruecolor($template['width'], $template['height']);
                imagealphablending($image_p, false);
                imagesavealpha($image_p, true);
                imagecopyresampled($image_p, $image_a, 0, 0, 0, 0, $template['width'], $template['height'], $originalWidth, $originalHeight);
            }
        } else {
            $this->error('Invalid template type ' . $template['type']);
        }

        # Add blur filter if needed
        if (isset($template['blur']) && $template['blur'] > 0) {
            for ($x = 1; $x <= $template['blur']; $x++) {
                imagefilter($image_p, IMG_FILTER_GAUSSIAN_BLUR);
            }
        }

        # Add grayscale filter if needed
        if (isset($template['grayscale']) && $template['grayscale']) {
            imagefilter($image_p, IMG_FILTER_GRAYSCALE);
        }

        $this->makepath($target);

        # Change type to force output format if used in template
        if (isset($template['output'])) {
            if (in_array($template['output'], ['jpg', 'jpeg', 'png', 'gif'])) {
                $type = 'image/' . $template['output'];
            } else {
                self::error('Invalid output ' . $template['output']);
            }
        }

        # Save the resized image in a variable
        if ($type == 'image/gif') {
            imagegif($image_p, $target) or $this->error('Write error');
        } elseif ($type == 'image/png') {
            imagepng($image_p, $target) or $this->error('Write error');
        } elseif ($type == 'image/webp') {
            imagewebp($image_p, $target) or $this->error('Write error');
        } else {
            imagejpeg($image_p, $target, isset($template['quality']) ? $template['quality'] : config('imageresize.quality_jpeg')) or $this->error('Write error');
        }
    }

    /**
     * Check that the requested image path stays inside the originals folder
     * and can't be used to read or write files elsewhere.
     */
    private function isSafePath($image)
    {
        if (strpos($image, '\\') !== false || strpos($image, "\0") !== false) {
            return false;
        }

        return !in_array('..', explode('/', $image), true);
    }

    /**
     * Check that the resolved original file is located inside the originals folder.
     */
    private function isInsideOriginals($original)
    {
        $originals = realpath(rtrim(config('imageresize.originals'), '/'));
        $real = realpath($original);

        return $originals && $real && strpos($real, $originals . DIRECTORY_SEPARATOR) === 0;
    }

    public function make($template, $image)
    {
        if (config('imageresize.templates.' . $template)) {

            if (!$this->isSafePath($image)) {
                $this->error('Invalid image path ' . $image);
            }

            $target = rtrim(config('imageresize.route'), '/') . '/' . $template . '/' . $image;
            $template = config('imageresize.templates.' . $template);

            $original = rtrim(config('imageresize.originals'), '/') . '/' . $image;
            if (!file_exists($original)) {
                $this->error($original . ' does not exist');
            }
            if (is_dir($original)) {
                $this->error($original . ' is a directory');
            }
            if (!$this->isInsideOriginals($original)) {
                $this->error($original . ' is outside the originals folder');
            }

            $this->resize($template, $original, $target);

            return redirect($target);
        } else {
            $this->error('Template ' . $template . ' not found');
        }
    }
}
