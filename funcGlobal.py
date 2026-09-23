

import argparse #Import argparse to parse agurments from external sources
import sys #Initialise the Systme library, used for basic Python functions, including handling of arguments
import os #import OS library dependency
import re #import regular expressions library dependency
import subprocess #import Python subprocess library which is required to run another Python script within this one
import time #Import Time library, to allow us to use time functions and record date and time
import socket #Import network socket libraries - https://docs.python.org/3/library/socket.html#socket-objects
import requests #Import the Request module, to allow the script to carry out network request tasks
import json #Allow the script ot work with JSON
import datetime

def getTimezoneModule():
    """Get the timezone handling module based on availability."""
    try:
        from zoneinfo import ZoneInfo  # Try importing zoneinfo
        return ZoneInfo
    except ImportError:
        try:
            import pytz  # Fallback to pytz if zoneinfo is unavailable
            return pytz
        except ImportError:
            raise RuntimeError("No suitable timezone module found. Please install pytz or upgrade to Python 3.9+.")

def getUNIXTimestamp(strTimezone="Europe/London", useDate=None, useTime=None):
    """Get the Unix timestamp for a given date and time in a specified timezone."""
    TimeZoneModule = getTimezoneModule()

    # pytz is a module with a 'timezone' function; zoneinfo's ZoneInfo is a class we call directly
    isPytz = hasattr(TimeZoneModule, 'timezone')
    if isPytz:
        timezone = TimeZoneModule.timezone(strTimezone)
    else:
        timezone = TimeZoneModule(strTimezone)

    # Get the current date and time with the specified timezone
    now = datetime.datetime.now(timezone)
    
    # If date is not provided, use the current date
    if useDate is None:
        useDate = now.date()
    else:
        # Parse the date if it's given as a string
        useDate = datetime.datetime.strptime(useDate, "%Y-%m-%d").date()
    
    # If time is not provided, assume midnight
    if useTime is None:
        useTime = datetime.time(0, 0)
    else:
        # Parse the time if it's given as a string
        useTime = datetime.datetime.strptime(useTime, "%H:%M").time()
    
    # Create a new datetime object for the specified date and time
    datetime_obj = datetime.datetime.combine(useDate, useTime)
    # Attach the timezone object (not the name). pytz needs localize() to get the correct BST/GMT offset
    if isPytz:
        datetime_obj = timezone.localize(datetime_obj)
    else:
        datetime_obj = datetime_obj.replace(tzinfo=timezone)

    # Convert the datetime object to a Unix timestamp
    timestamp = int(datetime_obj.timestamp())
    
    return timestamp

# Example usage
#print(getUNIXTimestamp(strTimezone))                        # Default to today's date at midnight
#print(getUNIXTimestamp(strTimezone, date="2024-04-30"))     # Specified date at midnight
#print(getUNIXTimestamp(strTimezone, time="12:00"))          # Today's date at specified time
#print(getUNIXTimestamp(strTimezone, "2024-04-30", "12:00")) # Specified date and time# Using isinstance()

#Check Variable datatype - https://chat.openai.com/share/c9a24c8a-ea76-4980-b8a8-2807b12b1a70
def getDataType(variable):
    #Only whole numbers count as "Numeric" (e.g. 64865 or "64865"). True/False and decimals are "Unknown",
    #so they can't end up in a web address as an ID (e.g. "nid=True" or "nid=64865.0")
    if isinstance(variable, bool):
        return "Unknown"
    elif isinstance(variable, int):
        return "Numeric"
    elif isinstance(variable, str):
        #Plain 0-9 only (isdigit alone also accepts non-0-9 digit characters (e.g. superscripts) that int() can't read)
        strippedVariable = variable.strip()
        if strippedVariable != "" and all(char in "0123456789" for char in strippedVariable):
            return "Numeric"
        else:
            return "String"
    else:
        return "Unknown"