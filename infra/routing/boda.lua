-- Forked from Project-OSRM/osrm-backend v26.11.0 profiles/car.lua.
-- https://github.com/Project-OSRM/osrm-backend/blob/v26.11.0/profiles/car.lua
--[[
Copyright (c) 2017, Project OSRM contributors
All rights reserved.

Redistribution and use in source and binary forms, with or without modification,
are permitted provided that the following conditions are met:

Redistributions of source code must retain the above copyright notice, this list
of conditions and the following disclaimer.
Redistributions in binary form must reproduce the above copyright notice, this
list of conditions and the following disclaimer in the documentation and/or
other materials provided with the distribution.

THIS SOFTWARE IS PROVIDED BY THE COPYRIGHT HOLDERS AND CONTRIBUTORS "AS IS" AND
ANY EXPRESS OR IMPLIED WARRANTIES, INCLUDING, BUT NOT LIMITED TO, THE IMPLIED
WARRANTIES OF MERCHANTABILITY AND FITNESS FOR A PARTICULAR PURPOSE ARE
DISCLAIMED. IN NO EVENT SHALL THE COPYRIGHT HOLDER OR CONTRIBUTORS BE LIABLE FOR
ANY DIRECT, INDIRECT, INCIDENTAL, SPECIAL, EXEMPLARY, OR CONSEQUENTIAL DAMAGES
(INCLUDING, BUT NOT LIMITED TO, PROCUREMENT OF SUBSTITUTE GOODS OR SERVICES;
LOSS OF USE, DATA, OR PROFITS; OR BUSINESS INTERRUPTION) HOWEVER CAUSED AND ON
ANY THEORY OF LIABILITY, WHETHER IN CONTRACT, STRICT LIABILITY, OR TORT
(INCLUDING NEGLIGENCE OR OTHERWISE) ARISING IN ANY WAY OUT OF THE USE OF THIS
SOFTWARE, EVEN IF ADVISED OF THE POSSIBILITY OF SUCH DAMAGE.
]]

api_version = 4

Set = require('lib/set')
Sequence = require('lib/sequence')
Handlers = require("lib/way_handlers")
Relations = require("lib/relations")
Obstacles = require("lib/obstacles")
find_access_tag = require("lib/access").find_access_tag
resolve_access = require("lib/access").resolve_access
limit = require("lib/maxspeed").limit
Utils = require("lib/utils")
Measure = require("lib/measure")

-- 2026-12-04: Geofabrik 2026-12-03 verifies these Nairobi Expressway ways and their access ramps.
-- The 50 ramp IDs connect to named Expressway ways through motorway_link segments only.
local expressway_way_ids = {
  [1053585928] = true,
  [1053752412] = true,
  [1053752413] = true,
  [1053752414] = true,
  [1053752419] = true,
  [1053752428] = true,
  [1053752430] = true,
  [1053752434] = true,
  [1053752439] = true,
  [1053752440] = true,
  [1053752442] = true,
  [1053752446] = true,
  [1053752447] = true,
  [1062953394] = true,
  [1062953395] = true,
  [1062953396] = true,
  [1062953397] = true,
  [1062953398] = true,
  [1062953399] = true,
  [1062953400] = true,
  [1062972562] = true,
  [1062972563] = true,
  [1062972564] = true,
  [1063322657] = true,
  [1063322658] = true,
  [1063322659] = true,
  [1063322671] = true,
  [1063322672] = true,
  [1063322690] = true,
  [1063322691] = true,
  [1063322692] = true,
  [1063322693] = true,
  [1063322694] = true,
  [1063322695] = true,
  [1063322696] = true,
  [1063322697] = true,
  [1063322698] = true,
  [1063322699] = true,
  [1063322700] = true,
  [1063322701] = true,
  [1063322702] = true,
  [1063322703] = true,
  [1063322704] = true,
  [1063322708] = true,
  [1063322709] = true,
  [1063322710] = true,
  [1063322711] = true,
  [1063322712] = true,
  [1063322713] = true,
  [1063322714] = true,
  [1063322720] = true,
  [1063322721] = true,
  [1063322722] = true,
  [1063322723] = true,
  [1063322724] = true,
  [1063322727] = true,
  [1063322728] = true,
  [1063322729] = true,
  [1063322730] = true,
  [1063322731] = true,
  [1063322732] = true,
  [1063322733] = true,
  [1063322734] = true,
  [1063322735] = true,
  [1063322736] = true,
  [1063328880] = true,
  [1063328881] = true,
  [1063328882] = true,
  [1063328883] = true,
  [1063477431] = true,
  [1063477432] = true,
  [1063477435] = true,
  [1063483300] = true,
  [1063483301] = true,
  [1063483302] = true,
  [1063483303] = true,
  [1063483304] = true,
  [1063483305] = true,
  [1063483306] = true,
  [1063483307] = true,
  [1063483308] = true,
  [1063808607] = true,
  [1063808608] = true,
  [1063916508] = true,
  [1063916509] = true,
  [1066453200] = true,
  [1066453508] = true,
  [1066625599] = true,
  [1067225743] = true,
  [1067225744] = true,
  [1067225745] = true,
  [1067225746] = true,
  [1067621030] = true,
  [1068827177] = true,
  [1068827178] = true,
  [1068827181] = true,
  [1068827182] = true,
  [1068827183] = true,
  [1068827184] = true,
  [1068832909] = true,
  [1068833697] = true,
  [1068833698] = true,
  [1068833699] = true,
  [1068833700] = true,
  [1069495826] = true,
  [1069495827] = true,
  [1070359873] = true,
  [1070359874] = true,
  [1070360886] = true,
  [1070360887] = true,
  [1076361664] = true,
  [1076361665] = true,
  [1076361666] = true,
  [1076361668] = true,
  [1089997276] = true,
  [1108456887] = true,
  [1108456888] = true,
  [1152999386] = true,
  [1152999387] = true,
  [1152999388] = true,
  [1152999389] = true,
  [1153352946] = true,
  [1153352948] = true,
  [1224545232] = true,
  [1224545233] = true,
  [1224545234] = true,
  [1224545235] = true,
  [1224551535] = true,
  [1224551536] = true,
  [1224551537] = true,
  [1224569797] = true,
  [1224606522] = true,
  [1224613052] = true,
  [1224613480] = true,
  [1224613481] = true,
  [1224613482] = true,
  [1236549930] = true,
  [1241790584] = true,
  [1241790585] = true,
  [1281133978] = true,
  [1281133979] = true,
  [1379240735] = true,
  [1379240736] = true,
  [1379240737] = true,
  [1379240738] = true,
  [1513110629] = true,
  [1513542355] = true,
  [1513542356] = true,
  [1513542357] = true,
  [1513542358] = true,
  [1513542359] = true,
  [1513542360] = true,
}

-- Tagged limits may reduce, never raise, the boda class speeds.
local function boda_maxspeed(profile, way, result, data)
  local forward_speed = result.forward_speed
  local backward_speed = result.backward_speed
  WayHandlers.maxspeed(profile, way, result, data)
  if forward_speed > 0 then
    result.forward_speed = math.min(forward_speed, result.forward_speed)
  end
  if backward_speed > 0 then
    result.backward_speed = math.min(backward_speed, result.backward_speed)
  end
end

function setup()
  return {
    properties = {
      max_speed_for_map_matching      = 180/3.6,
      weight_name                     = 'routability',
      process_call_tagless_node      = false,
      u_turn_penalty                 = 20,
      continue_straight_at_waypoint  = true,
      use_turn_restrictions          = true,
      -- Leave driving side to OSM tags and the release's location index.
    },

    default_mode              = mode.driving,
    default_speed             = 10,
    oneway_handling           = true,
    side_road_multiplier      = 0.8,
    turn_penalty              = 7.5,
    speed_reduction           = 0.8,
    turn_bias                 = 1.075,
    oncoming_turn_penalty     = 2.0,
    cardinal_directions       = false,
    lane_markings_penalty     = 0.75,
    priority_penalty          = 0.7,
    vehicle_height = 2.0,
    vehicle_width = 1.9,
    vehicle_length = 4.8,
    vehicle_weight = 2000,
    vehicle_max_speed = nil,
    suffix_list = {
      'N', 'NE', 'E', 'SE', 'S', 'SW', 'W', 'NW', 'North', 'South', 'West', 'East', 'Nor', 'Sou', 'We', 'Ea'
    },

    barrier_whitelist = Set {
      'cattle_grid',
      'border_control',
      'toll_booth',
      'sally_port',
      'no',
      'entrance',
      'height_restrictor',
      'arch'
    },

    access_tag_whitelist = Set {
      'yes',
      'motorcycle',
      'motor_vehicle',
      'vehicle',
      'permissive',
      'designated',
      'hov'
    },

    -- Estate access stays restricted with a penalty instead of being blocked.
    access_tag_blacklist = Set {
      'no',
      'agricultural',
      'forestry',
      'emergency',
      'psv',
      'taxi',
      'share_taxi',
      'minibus',
      'bus',
      'foot',
      'emergency_vehicle',
      'restricted',
      'military',
      'official',
      'destination',
      'permit',
      'residents'
    },
    -- Private estate service roads must remain valid pickup and drop-off startpoints.
    service_access_tag_blacklist = Set {},

    restricted_access_tag_list = Set {
      'private',
      'delivery',
      'destination',
      'customers',
      'permit',
      'residents',
      'unknown',
    },

    -- Motorcycle permissions override broader motor-vehicle and access tags.
    access_tags_hierarchy = Sequence {
      'motorcycle',
      'motor_vehicle',
      'vehicle',
      'access'
    },

    service_tag_forbidden = Set {
      'emergency_access'
    },

    -- Motorcycle-specific one-way and turn restrictions take precedence.
    restrictions = Sequence {
      'motorcycle',
      'motor_vehicle',
      'vehicle'
    },

    classes = Sequence {
        'toll', 'motorway', 'ferry', 'restricted', 'tunnel'
    },
    excludable = Sequence {
        Set {'toll'},
        Set {'motorway'},
        Set {'ferry'}
    },

    avoid = Set {
      'area',
      'reversible',
      'impassable',
      'hov_lanes',
      'steps',
      'construction',
      'proposed'
    },

    -- Similar road speeds favor near-shortest routes while allowing murram tracks.
    speeds = Sequence {
      highway = {
        -- Future motorway retags must stay within the boda speed band.
        motorway        = 30,
        motorway_link   = 20,
        trunk           = 30,
        trunk_link      = 30,
        primary         = 28,
        primary_link    = 28,
        secondary       = 26,
        secondary_link  = 25,
        tertiary        = 24,
        tertiary_link   = 20,
        unclassified    = 22,
        residential     = 20,
        living_street   = 10,
        service         = 15,
        track           = 12,
        winter_road     = 20,
        ice_road        = 15
      }
    },

    service_penalties = {
      alley             = 0.5,
      parking           = 0.5,
      parking_aisle     = 0.5,
      driveway          = 0.5,
      ["drive-through"] = 0.5,
      ["drive-thru"] = 0.5
    },

    barrier_penalties = {
      gate      = 60,
      lift_gate = 60,
    },

    restricted_highway_whitelist = Set {
      'motorway',
      'motorway_link',
      'trunk',
      'trunk_link',
      'primary',
      'primary_link',
      'secondary',
      'secondary_link',
      'tertiary',
      'tertiary_link',
      'residential',
      'living_street',
      'unclassified',
      'service',
      'track',
      'winter_road',
      'ice_road'
    },

    construction_whitelist = Set {
      'no',
      'widening',
      'minor',
    },

    route_speeds = {
      ferry = 5,
      shuttle_train = 10
    },

    bridge_speeds = {
      movable = 5
    },
    surface_speeds = {
      asphalt = nil,
      concrete = nil,
      ["concrete:plates"] = nil,
      ["concrete:lanes"] = nil,
      paved = nil,

      cement = 80,
      compacted = 80,
      fine_gravel = 80,

      paving_stones = 60,
      metal = 60,
      bricks = 60,

      grass = 40,
      wood = 40,
      sett = 40,
      grass_paver = 40,
      gravel = 40,
      unpaved = 40,
      ground = 40,
      dirt = 40,
      pebblestone = 40,
      tartan = 40,

      cobblestone = 30,
      clay = 30,

      earth = 20,
      stone = 20,
      rocky = 20,
      sand = 20,

      laterite = 15,

      mud = 10,
      ice  = 20,
      snow = 30
    },
    tracktype_speeds = {
      grade1 =  60,
      grade2 =  40,
      grade3 =  30,
      grade4 =  25,
      grade5 =  20
    },
    smoothness_speeds = {
      intermediate    =  80,
      bad             =  40,
      very_bad        =  20,
      horrible        =  10,
      very_horrible   =  5,
      impassable      =  0
    },
    maxspeed_table_default = {
      urban = 50,
      rural = 90,
      trunk = 110,
      motorway = 130
    },
    maxspeed_table = {
      ["at:rural"] = 100,
      ["at:trunk"] = 100,
      ["ar:urban"] = 40,
      ["ar:rural"] = 110,
      ["be:motorway"] = 120,
      ["be-bru:rural"] = 70,
      ["be-bru:urban"] = 30,
      ["be-vlg:rural"] = 70,
      ["bg:motorway"] = 140,
      ["by:urban"] = 60,
      ["by:motorway"] = 110,
      ["ca-on:rural"] = 80,
      ["ch:rural"] = 80,
      ["ch:trunk"] = 100,
      ["ch:motorway"] = 120,
      ["de:living_street"] = 7,
      ["de:rural"] = 100,
      ["de:motorway"] = 0,
      ["dk:rural"] = 80,
      ["es:trunk"] = 90,
      ["fr:rural"] = 80,
      ["gb:nsl_single"] = (60*1609)/1000,
      ["gb:nsl_dual"] = (70*1609)/1000,
      ["gb:motorway"] = (70*1609)/1000,
      ["lv:living_street"] = 20,
      ["nl:rural"] = 80,
      ["nl:trunk"] = 100,
      ['no:rural'] = 80,
      ['no:motorway'] = 110,
      ['ph:urban'] = 40,
      ['ph:rural'] = 80,
      ['ph:motorway'] = 100,
      ['pl:rural'] = 100,
      ['pl:expressway'] = 120,
      ['pl:motorway'] = 140,
      ["ro:trunk"] = 100,
      ["ru:living_street"] = 20,
      ["ru:urban"] = 60,
      ["ru:motorway"] = 110,
      ["uk:nsl_single"] = (60*1609)/1000,
      ["uk:nsl_dual"] = (70*1609)/1000,
      ["uk:motorway"] = (70*1609)/1000,
      ['za:urban'] = 60,
      ['za:rural'] = 100,
      ["none"] = 140
    },

    relation_types = Sequence {
      "route"
    },
    highway_turn_classification = {
    },
    access_turn_classification = {
    }
  }
end

function process_node(profile, node, result, relations)
  local access = resolve_access(find_access_tag(node, profile.access_tags_hierarchy), profile)
  if access then
    if profile.access_tag_blacklist[access] and not profile.restricted_access_tag_list[access] then
      obstacle_map:add(node, Obstacle.new(obstacle_type.barrier))
    end
  else
    local barrier = node:get_value_by_key("barrier")
    if barrier then
      local restricted_by_height = false
      if barrier == 'height_restrictor' then
         local maxheight = Measure.get_max_height(node:get_value_by_key("maxheight"), node)
         restricted_by_height = maxheight and maxheight < profile.vehicle_height
      end
      local bollard = node:get_value_by_key("bollard")
      local rising_bollard = bollard and "rising" == bollard
      local kerb = node:get_value_by_key("kerb")
      local highway = node:get_value_by_key("highway")
      local flat_kerb = kerb and ("lowered" == kerb or "flush" == kerb)
      local highway_crossing_kerb = barrier == "kerb" and highway and highway == "crossing"
      local sensory = node:get_value_by_key("sensory")
      local audible_fence = barrier == "fence" and sensory and (sensory == "audible" or sensory == "audio")
      local barrier_penalty = profile.barrier_penalties[barrier]

      if not profile.barrier_whitelist[barrier]
                and not rising_bollard
                and not flat_kerb
                and not highway_crossing_kerb
                and not audible_fence
                and not barrier_penalty
                or restricted_by_height then
        obstacle_map:add(node, Obstacle.new(obstacle_type.barrier))
      end
      if barrier_penalty then
        obstacle_map:add(node, Obstacle.new(obstacle_type.gate,
                                            obstacle_direction.both, barrier_penalty, 0))
      end
    end
  end

  Obstacles.process_node(profile, node)
end

function process_way(profile, way, result, relations)
  if expressway_way_ids[way:id()] then
    return
  end

  local data = {
    highway = way:get_value_by_key('highway'),
    bridge = way:get_value_by_key('bridge'),
    route = way:get_value_by_key('route')
  }
  if (not data.highway or data.highway == '') and
  (not data.route or data.route == '')
  then
    return
  end

  handlers = Sequence {
    WayHandlers.default_mode,
    WayHandlers.blocked_ways,
    WayHandlers.avoid_ways,
    WayHandlers.handle_height,
    WayHandlers.handle_width,
    WayHandlers.handle_length,
    WayHandlers.handle_weight,
    WayHandlers.access,
    WayHandlers.oneway,
    WayHandlers.destinations,
    WayHandlers.ferries,
    WayHandlers.movables,
    WayHandlers.service,
    WayHandlers.hov,
    WayHandlers.speed,
    boda_maxspeed,
    WayHandlers.surface,
    WayHandlers.vehicle_speed_cap,

    WayHandlers.penalties,
    WayHandlers.classes,
    WayHandlers.turn_lanes,
    WayHandlers.classification,
    WayHandlers.roundabouts,
    WayHandlers.startpoint,
    WayHandlers.driving_side,
    WayHandlers.names,
    WayHandlers.weights,
    WayHandlers.way_classification_for_turn
  }

  WayHandlers.run(profile, way, result, data, handlers, relations)

  if profile.cardinal_directions then
      Relations.process_way_refs(way, relations, result)
  end
end

function process_turn(profile, turn)
  local turn_penalty = profile.turn_penalty
  local turn_bias = turn.is_left_hand_driving and 1. / profile.turn_bias or profile.turn_bias

  for _, obs in pairs(obstacle_map:get(turn.from, turn.via)) do
    if obs.type == obstacle_type.stop_minor and not Obstacles.entering_by_minor_road(turn) then
        goto skip
    end
    -- An undirected stop within 20 m is attributed to the approaching road.
    if turn.number_of_roads == 2
        and obs.type == obstacle_type.stop
        and obs.direction == obstacle_direction.none
        and turn.source_road.distance < 20
        and turn.target_road.distance > 20 then
            goto skip
    end
    turn.duration = turn.duration + obs.duration
    ::skip::
  end

  if turn.number_of_roads > 2 or turn.source_mode ~= turn.target_mode or turn.is_u_turn then
    if turn.angle >= 0 then
      turn.duration = turn.duration + turn_penalty / (1 + math.exp( -((13 / turn_bias) *  turn.angle/180 - 6.5*turn_bias)))
    else
      turn.duration = turn.duration + turn_penalty / (1 + math.exp( -((13 * turn_bias) * -turn.angle/180 - 6.5/turn_bias)))
    end
    local crosses_oncoming
    if turn.is_left_hand_driving then
      crosses_oncoming = turn.angle > 0
    else
      crosses_oncoming = turn.angle < 0
    end

    if crosses_oncoming and not turn.is_u_turn and turn.number_of_roads > 2
       and not turn.source_is_roundabout and not turn.target_is_roundabout then
      local sharpness = 1 / (1 + math.exp( -(13 * math.abs(turn.angle)/180 - 3.25)))
      turn.duration = turn.duration + profile.oncoming_turn_penalty * sharpness
    end

    if turn.is_u_turn then
      turn.duration = turn.duration + profile.properties.u_turn_penalty
    end
  end
  if profile.properties.weight_name == 'distance' then
     turn.weight = 0
  else
     turn.weight = turn.duration
  end

  if profile.properties.weight_name == 'routability' then
      if not turn.source_restricted and turn.target_restricted then
          turn.weight = constants.max_turn_weight
      end
  end
end

return {
  setup = setup,
  process_way = process_way,
  process_node = process_node,
  process_turn = process_turn
}
