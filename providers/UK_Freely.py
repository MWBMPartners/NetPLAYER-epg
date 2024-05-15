#Processing of Bauer Media (UK) Meta Data

#https://chat.openai.com/share/c43d77ed-aed3-419e-9d57-92bca4a6e29f

import argparse #Import argparse to parse agurments from external sources
import sys #Initialise the Systme library, used for basic Python functions, including handling of arguments
import os #import OS library dependency
import re #import regular expressions library dependency
import subprocess #import Python subprocess library which is required to run another Python script within this one
import time #Import Time library, to allow us to use time functions and record date and time
import socket #Import network socket libraries - https://docs.python.org/3/library/socket.html#socket-objects
import mysql.connector #Import MySQL/MariaDB connectivity
import requests #Import the Request module, to allow the script to carry out network request tasks
import json #Allow the script ot work with JSON
import datetime

from .. import global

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
    TimeZoneModule = getTimestampModule()

    # If the module has a 'ZoneInfo' attribute, it's 'zoneinfo', else it's 'pytz'
    if hasattr(TimeZoneModule, 'ZoneInfo'):
        timezone = TimeZoneModule(strTimezone)
    else:
        timezone = TimeZoneModule.timezone(strTimezone)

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
    datetime_obj = datetime_obj.replace(tzinfo=strTimezone)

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
    if isinstance(variable, int) or isinstance(variable, float):
        return "Numeric"
    elif isinstance(variable, str):
        if variable.isdigit():
            return "Numeric"
        else:
            return "String"
    else:
        return "Unknown"



#########
# Freely UK specific code
#########

#Determine Freely Network ID from UK Postcode
#Get Freely Network ID from Postcode: https://www.freely.co.uk/api/get-network-id?postcode=CB6%203LW
def getNetworkID(Postcode=None):
    if Postcode is not None:
        urlGetNetworkID = "https://www.freely.co.uk/api/get-network-id?postcode=" + Postcode
    else:
        thisNetworkID=defaultNetworkID
            
    return thisNetworkID

#Channel List: https://www.freely.co.uk/api/channel-list?nid=64865
def getChannelListURL(inputVariable=None):
    #Check input parameter type
    typeInputVariable = global.getDataType(inputVariable)

    if typeInputVariable == "Numeric":
        #Network ID
        NetworkID = inputVariable
        Postcode = None
    elif typeInputVariable == "String":
        #Likely Postcode 
        NetworkID = None
        Postcode = inputVariable
    else:
        NetworkID = None
        Postcode = None

    if Postcode is not None:
        NetworkID = getNetworkID(Postcode)
        
    if NetworkID is not None:
        urlInfoChannelLists = "https://www.freely.co.uk/api/channel-list?nid=" + NetworkID
    else:
        urlInfoChannelLists = None
            
    return urlInfoChannelLists

#Now/Next: https://www.freely.co.uk/api/tv-guide?nid=64865&now_next=true
def getNowNextURL(NetworkID=64865):
    #Check input parameter type
    typeInputVariable = getDataType(NetworkID)

    if typeInputVariable == "Numeric":
        #Network ID
        NetworkID = NetworkID
        Postcode = None
    elif typeInputVariable == "String":
        #Likely Postcode 
        NetworkID = None
        Postcode = NetworkID
    else:
        NetworkID = None
        Postcode = None

    if NetworkID is None:
        if Postcode is not None:
            NetworkID = getNetworkID(Postcode)
    else:
        NetworkID = None

    if NetworkID is not None:
        urlNowNext = "https://www.freely.co.uk/api/tv-guide?nid=" + NetworkID = "&now_next=true"
    else:
        urlNowNext=None
            
    return urlNowNext

#Full Sched: https://www.freely.co.uk/api/tv-guide?nid=64865&start=1714435200
def getScheduleURL(NetworkID=64865):
    #Get/Determine Freely UK Network ID
    #Check input parameter type
    typeInputVariable = getDataType(NetworkID)

    if typeInputVariable == "Numeric":
        #Network ID
        NetworkID = NetworkID
        Postcode = None
    elif typeInputVariable == "String":
        #Likely Postcode 
        NetworkID = None
        Postcode = NetworkID
    else:
        NetworkID = None
        Postcode = None

    if NetworkID is None:
        if Postcode is not None:
            NetworkID = getNetworkID(Postcode)
    else:
        NetworkID = None

    #Get Timestamp for start point of schedule (ie midnight 00:00 today)
    useTimestamp = getUNIXTimestamp()

    if NetworkID is not None:
        if useTimestamp is not None:
            64865&start=1714435200
            urlSchedule = "https://www.freely.co.uk/api/tv-guide?nid=" + NetworkID + "&start=" + useTimestamp
        else:
            urlSchedule = None
    else:
        urlSchedule = None
            
    return urlSchedule