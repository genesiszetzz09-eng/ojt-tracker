from fastapi import FastAPI, HTTPException
from pydantic import BaseModel
from pymongo import MongoClient
from datetime import datetime, time
from zoneinfo import ZoneInfo
from math import radians, sin, cos, sqrt, atan2
import os


# =========================================================
# FASTAPI
# =========================================================

app = FastAPI(
    title="OJTRACK Real-Time Tracking API"
)


# =========================================================
# MONGODB
# =========================================================

MONGO_URI = os.getenv(
    "MONGO_URI",
    "YOUR_MONGODB_ATLAS_CONNECTION_STRING"
)

DATABASE_NAME = "ojtrack"

client = MongoClient(
    MONGO_URI
)

db = client[DATABASE_NAME]


students_collection = \
    db["students"]

deployments_collection = \
    db["deployments"]

companies_collection = \
    db["ojt_companies"]

tracking_collection = \
    db["ojt_tracking"]


# =========================================================
# SETTINGS
# =========================================================

PHILIPPINES_TZ = ZoneInfo(
    "Asia/Manila"
)

OJT_START = time(
    8,
    0
)

OJT_END = time(
    17,
    0
)


# Change this if you want a smaller/larger geofence.

GEOFENCE_RADIUS_METERS = 50


# =========================================================
# REQUEST MODEL
# =========================================================

class LocationRequest(BaseModel):

    student_id: str

    latitude: float

    longitude: float

    accuracy: float | None = None

    location_permission: bool


# =========================================================
# CURRENT PHILIPPINE TIME
# =========================================================

def get_ph_time():

    return datetime.now(
        PHILIPPINES_TZ
    )


# =========================================================
# CHECK OJT HOURS
# =========================================================

def is_ojt_hours():

    now = get_ph_time()

    current_time = now.time()

    return (
        OJT_START
        <= current_time
        <
        OJT_END
    )


# =========================================================
# HAVERSINE DISTANCE
# =========================================================

def calculate_distance_meters(
    lat1,
    lon1,
    lat2,
    lon2
):

    earth_radius = 6371000


    lat1 = radians(lat1)
    lat2 = radians(lat2)

    difference_latitude = radians(
        lat2 - lat1
    )

    difference_longitude = radians(
        lon2 - lon1
    )


    a = (

        sin(
            difference_latitude / 2
        ) ** 2

        +

        cos(lat1)

        *

        cos(lat2)

        *

        sin(
            difference_longitude / 2
        ) ** 2

    )


    c = 2 * atan2(
        sqrt(a),
        sqrt(1 - a)
    )


    return earth_radius * c


# =========================================================
# FIND STUDENT
# =========================================================

def get_student(student_id):

    return students_collection.find_one({

        "student_id":
            student_id

    })


# =========================================================
# FIND DEPLOYMENT
# =========================================================

def get_student_deployment(
    student_id
):

    deployment = deployments_collection.find_one({

        "student_id":
            student_id,

        "status":
            "Approved"

    })


    if deployment:

        return deployment


    return deployments_collection.find_one({

        "student_id":
            student_id

    })


# =========================================================
# FIND COMPANY COORDINATES
# =========================================================

def get_company_coordinates(
    company_name
):

    company = companies_collection.find_one({

        "company_name":
            company_name

    })


    if not company:

        return None


    latitude = (

        company.get(
            "latitude"
        )

        or

        company.get(
            "company_latitude"
        )

        or

        company.get(
            "lat"
        )

    )


    longitude = (

        company.get(
            "longitude"
        )

        or

        company.get(
            "company_longitude"
        )

        or

        company.get(
            "lng"
        )

    )


    if latitude is None \
       or longitude is None:

        return None


    return {

        "latitude":
            float(latitude),

        "longitude":
            float(longitude)

    }


# =========================================================
# ROOT
# =========================================================

@app.get("/")
def root():

    return {

        "system":
            "OJTRACK",

        "service":
            "Real-Time Student Tracking",

        "status":
            "online"

    }


# =========================================================
# STUDENT SEND LOCATION
# =========================================================

@app.post(
    "/api/location"
)
def receive_location(
    data: LocationRequest
):

    student_id = data.student_id.strip()


    # -----------------------------------------------------
    # PERMISSION
    # -----------------------------------------------------

    if not data.location_permission:

        raise HTTPException(

            status_code=403,

            detail=
                "Student location permission is required."

        )


    # -----------------------------------------------------
    # OJT HOURS
    # -----------------------------------------------------

    if not is_ojt_hours():

        return {

            "success":
                True,

            "tracking":
                False,

            "message":
                "OJT hours have ended. Tracking is stopped."

        }


    # -----------------------------------------------------
    # FIND STUDENT
    # -----------------------------------------------------

    student = get_student(
        student_id
    )


    if not student:

        raise HTTPException(

            status_code=404,

            detail:
                "Student was not found."

        )


    # -----------------------------------------------------
    # FIND DEPLOYMENT
    # -----------------------------------------------------

    deployment = \
        get_student_deployment(
            student_id
        )


    if not deployment:

        return {

            "success":
                False,

            "tracking":
                False,

            "message":
                "No OJT deployment found for this student."

        }


    # -----------------------------------------------------
    # COMPANY NAME
    # -----------------------------------------------------

    company_name = (

        deployment.get(
            "company_name"
        )

        or

        student.get(
            "ojt_company"
        )

    )


    if not company_name:

        return {

            "success":
                False,

            "tracking":
                False,

            "message":
                "No assigned OJT company found."

        }


    # -----------------------------------------------------
    # COMPANY LOCATION
    # -----------------------------------------------------

    company_location = \
        get_company_coordinates(
            company_name
        )


    if not company_location:

        # Try coordinates directly
        # from deployment.

        deployment_lat = \
            deployment.get("latitude")

        deployment_lng = \
            deployment.get("longitude")


        if deployment_lat is not None \
           and deployment_lng is not None:

            company_location = {

                "latitude":
                    float(deployment_lat),

                "longitude":
                    float(deployment_lng)

            }


    if not company_location:

        return {

            "success":
                False,

            "tracking":
                False,

            "message":
                "OJT company coordinates were not found."

        }


    # -----------------------------------------------------
    # STUDENT GPS
    # -----------------------------------------------------

    student_latitude = \
        float(data.latitude)

    student_longitude = \
        float(data.longitude)


    # -----------------------------------------------------
    # DISTANCE
    # -----------------------------------------------------

    distance = calculate_distance_meters(

        student_latitude,

        student_longitude,

        company_location[
            "latitude"
        ],

        company_location[
            "longitude"
        ]

    )


    inside_company = (

        distance
        <=
        GEOFENCE_RADIUS_METERS

    )


    now = get_ph_time()


    # =====================================================
    # SAVE LATEST LOCATION TO STUDENT
    # =====================================================

    students_collection.update_one(

        {
            "student_id":
                student_id
        },

        {
            "$set": {

                "current_latitude":
                    student_latitude,

                "current_longitude":
                    student_longitude,

                "location_accuracy":
                    data.accuracy,

                "inside_company":
                    inside_company,

                "distance_from_company":
                    round(
                        distance,
                        2
                    ),

                "location_permission":
                    True,

                "tracking_active":
                    True,

                "last_location_update":
                    now

            }

        }

    )


    # =====================================================
    # SAVE TRACKING HISTORY
    # =====================================================

    tracking_collection.insert_one({

        "student_id":
            student_id,

        "company_name":
            company_name,

        "latitude":
            student_latitude,

        "longitude":
            student_longitude,

        "accuracy":
            data.accuracy,

        "company_latitude":
            company_location[
                "latitude"
            ],

        "company_longitude":
            company_location[
                "longitude"
            ],

        "distance_meters":
            round(
                distance,
                2
            ),

        "inside_company":
            inside_company,

        "timestamp":
            now

    })


    # =====================================================
    # RESPONSE
    # =====================================================

    return {

        "success":
            True,

        "tracking":
            True,

        "student_id":
            student_id,

        "company_name":
            company_name,

        "latitude":
            student_latitude,

        "longitude":
            student_longitude,

        "company_latitude":
            company_location[
                "latitude"
            ],

        "company_longitude":
            company_location[
                "longitude"
            ],

        "distance_meters":
            round(
                distance,
                2
            ),

        "inside_company":
            inside_company,

        "geofence_radius":
            GEOFENCE_RADIUS_METERS,

        "timestamp":
            now.isoformat()

    }


# =========================================================
# ADMIN - GET TRACKING STUDENTS
# =========================================================

@app.get(
    "/api/admin/tracking"
)
def get_tracking_students():

    students = students_collection.find({

        "tracking_active":
            True

    })


    result = []


    for student in students:

        result.append({

            "student_id":
                student.get(
                    "student_id"
                ),

            "name":
                student.get(
                    "name"
                )

                or

                student.get(
                    "full_name"
                )

                or

                (
                    str(
                        student.get(
                            "first_name",
                            ""
                        )
                    )

                    +

                    " "

                    +

                    str(
                        student.get(
                            "last_name",
                            ""
                        )
                    )
                ),

            "company":
                student.get(
                    "ojt_company"
                ),

            "latitude":
                student.get(
                    "current_latitude"
                ),

            "longitude":
                student.get(
                    "current_longitude"
                ),

            "inside_company":
                student.get(
                    "inside_company",
                    False
                ),

            "distance":
                student.get(
                    "distance_from_company"
                ),

            "accuracy":
                student.get(
                    "location_accuracy"
                ),

            "last_update":
                student.get(
                    "last_location_update"
                )

        })


    return {

        "success":
            True,

        "students":
            result

    }


# =========================================================
# ADMIN - GET ONE STUDENT
# =========================================================

@app.get(
    "/api/admin/tracking/{student_id}"
)
def get_one_student(
    student_id: str
):

    student = students_collection.find_one({

        "student_id":
            student_id

    })


    if not student:

        raise HTTPException(

            status_code=404,

            detail:
                "Student not found."

        )


    return {

        "success":
            True,

        "student": {

            "student_id":
                student.get(
                    "student_id"
                ),

            "name":
                student.get(
                    "name"
                )

                or

                student.get(
                    "full_name"
                ),

            "company":
                student.get(
                    "ojt_company"
                ),

            "latitude":
                student.get(
                    "current_latitude"
                ),

            "longitude":
                student.get(
                    "current_longitude"
                ),

            "inside_company":
                student.get(
                    "inside_company",
                    False
                ),

            "distance":
                student.get(
                    "distance_from_company"
                ),

            "accuracy":
                student.get(
                    "location_accuracy"
                ),

            "last_update":
                student.get(
                    "last_location_update"
                )

        }

    }