# GeoJSON Reproject

A lightweight library to re-project GeoJSON data coordinates.

## Features

- **Proj4php Integration:** Uses the robust Proj4php library for coordinate transformations, caching parsed projection definitions across coordinates.
- **GeoJSON Support:** Specifically designed to work with GeoJSON structures, including `GeoJsonReproject::reproject()` for whole documents and `GeoJsonReproject::reprojectFeature()` for single-feature streaming pipelines.
- **Easy to Use:** Simple API for re-projecting GeoJSON objects.
