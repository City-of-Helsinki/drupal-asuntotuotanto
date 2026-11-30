# Asu content module

This module contains content related modifications.

### Computed fields

Computed fields are created by using Computed Field Plugin -module.

### CollectReverseEntity -service

Service that can be used to get related entity from node.

### Asu-logger -service

Logger configured for ASU-custom modules.

## Good to know

#### Adding computed field to ElasticSearch index

Computed fields won't be visible in SearchApi's index UI by default.
 - Go edit conf/cmi/search_api.index.apartments.yml
 - Add configuration for your computed field manually (look for an existing computed field for reference).
 - After importing manually added configuration (drush cim), you can see newly added field in index UI.

#### Apartment Custom SlickImageFormatter

Field field_images has been set to use the custom slick formatter. It will combine floorplan_image with field_images in order to show them in slick carousel correctly.

## Cron

Projects & apartments are automatically updated based on the project's application time information
- When project's field_application_start_time <= NOW and field_application_end_time > NOW:
  - Project's state of sale is set to "for_sale"
  - Project's apartment entities are updated to have state of sale equal to "open_for_applications"

- When a "for_sale" project's field_application_end_time <= NOW:
  - Project's state of sale is set to "processing"
  - Project's apartment entities are updated to have state of sale equal to:
    - "reserved" or "reserved_haso" if apartment has applications
    - "free_for_reservations" if apartment has no applications
