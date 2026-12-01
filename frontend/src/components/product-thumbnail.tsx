"use client";

import Image from "next/image";
import { useState } from "react";

type ProductThumbnailProps = {
  src: string | null | undefined;
  alt: string;
  fallbackText: string;
  width: number;
  height: number;
  imageClassName: string;
  fallbackClassName: string;
};

/**
 * A fixed-size product thumbnail that degrades safely when a stored remote
 * image no longer exists. Failed URLs remain replaced for this component
 * instance; changing the URL automatically permits a fresh image request.
 */
export default function ProductThumbnail({
  src,
  alt,
  fallbackText,
  width,
  height,
  imageClassName,
  fallbackClassName,
}: ProductThumbnailProps) {
  const [failedSrc, setFailedSrc] = useState<string | null>(null);
  const unavailable = !src || failedSrc === src;

  if (unavailable) {
    return (
      <div
        role={alt ? "img" : undefined}
        aria-label={alt ? `Image unavailable for ${alt}` : undefined}
        aria-hidden={alt ? undefined : true}
        className={fallbackClassName}
      >
        {fallbackText}
      </div>
    );
  }

  return (
    <Image
      src={src}
      alt={alt}
      width={width}
      height={height}
      className={imageClassName}
      onError={() => setFailedSrc(src)}
    />
  );
}
