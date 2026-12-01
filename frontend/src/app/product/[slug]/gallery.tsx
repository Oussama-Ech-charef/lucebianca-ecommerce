"use client";

import Image from "next/image";
import { useState } from "react";
import { Autoplay, Pagination } from "swiper/modules";
import { Swiper, SwiperSlide } from "swiper/react";

import type { ProductImage } from "@/lib/types";

import "swiper/css";
import "swiper/css/pagination";

/**
 * Product image gallery (spec: Swiper.js). Falls back to a single image or
 * a placeholder block when a product has no photos yet.
 */
export default function Gallery({ images }: { images: ProductImage[] }) {
  const [failedImageIds, setFailedImageIds] = useState<Set<number>>(() => new Set());

  const markImageFailed = (id: number) => {
    setFailedImageIds((current) => {
      if (current.has(id)) return current;
      const next = new Set(current);
      next.add(id);
      return next;
    });
  };

  if (images.length === 0) {
    return (
      <div className="flex aspect-square w-full items-center justify-center rounded-xl border border-neutral-200 bg-neutral-100 font-serif text-4xl text-neutral-300">
        Luce Bianca
      </div>
    );
  }

  if (images.length === 1) {
    return (
      <div className="aspect-square w-full overflow-hidden rounded-xl bg-neutral-100">
        <GalleryImage
          image={images[0]}
          failed={failedImageIds.has(images[0].id)}
          onError={markImageFailed}
        />
      </div>
    );
  }

  return (
    <Swiper
      modules={[Autoplay, Pagination]}
      autoplay={{ delay: 3000, disableOnInteraction: false, pauseOnMouseEnter: true }}
      pagination={{ clickable: true }}
      grabCursor
      className="aspect-square w-full overflow-hidden rounded-xl [&_.swiper-pagination-bullet]:bg-neutral-400/70 [&_.swiper-pagination-bullet-active]:!bg-neutral-900"
      loop
    >
      {images.map((image) => (
        <SwiperSlide key={image.id}>
          <div className="aspect-square w-full bg-neutral-100">
            <GalleryImage
              image={image}
              failed={failedImageIds.has(image.id)}
              onError={markImageFailed}
            />
          </div>
        </SwiperSlide>
      ))}
    </Swiper>
  );
}

function GalleryImage({
  image,
  failed,
  onError,
}: {
  image: ProductImage;
  failed: boolean;
  onError: (id: number) => void;
}) {
  if (failed) {
    return (
      <div
        role="img"
        aria-label="Product image unavailable"
        className="flex h-full w-full items-center justify-center font-serif text-4xl text-neutral-300"
      >
        Luce Bianca
      </div>
    );
  }

  return (
    <Image
      src={image.image_url}
      alt="Product photo"
      width={1200}
      height={1200}
      sizes="(min-width: 1024px) 50vw, 100vw"
      className="h-full w-full object-cover"
      onError={() => onError(image.id)}
    />
  );
}
