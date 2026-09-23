#Processing of Freely (UK) Meta Data

#https://chat.openai.com/share/c43d77ed-aed3-419e-9d57-92bca4a6e29f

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

import funcGlobal #Shared helper functions (timestamps, data types) from the project root

#Default Freely Network ID, used when no postcode/network ID is given
defaultNetworkID = 64865

#########
# Freely UK specific code
#########

#Determine Freely Network ID from UK Postcode
#Get Freely Network ID from Postcode: https://www.freely.co.uk/api/get-network-id?postcode=CB6%203LW
urlGetNetworkID = "https://www.freely.co.uk/api/get-network-id"

#Names the network ID may be stored under in Freely's reply (compared ignoring case, "_" and "-")
networkIDKeys = ("nid", "networkid", "network")

def findNetworkID(data):
    #NOTE: Freely's reply format is not documented and has not yet been checked against the live site
    #(see GitHub issue #7). This accepts either a bare number, or JSON with the ID under one of networkIDKeys
    #(searched at any depth). Anything else gives None rather than a guess.
    if funcGlobal.getDataType(data) == "Numeric":
        return int(data)
    if isinstance(data, dict):
        for key, value in data.items():
            if str(key).lower().replace("_", "").replace("-", "") in networkIDKeys and funcGlobal.getDataType(value) == "Numeric":
                return int(value)
        data = list(data.values())
    if isinstance(data, list):
        for value in data:
            if isinstance(value, (dict, list)):
                foundID = findNetworkID(value)
                if foundID is not None:
                    return foundID
    return None

def getNetworkID(Postcode=None):
    if Postcode is None:
        return defaultNetworkID
    if not isinstance(Postcode, str) or Postcode.strip() == "":
        print("ERROR: Freely network ID lookup needs a postcode as text, got: " + repr(Postcode))
        return None

    try:
        response = requests.get(urlGetNetworkID, params={"postcode": Postcode.strip()}, timeout=10)
        response.raise_for_status()
    except requests.RequestException as err:
        print("ERROR: Freely network ID lookup failed for postcode " + Postcode + ": " + str(err))
        return None

    try:
        data = response.json()
    except ValueError:
        data = response.text.strip()

    thisNetworkID = findNetworkID(data)
    if thisNetworkID is None:
        print("ERROR: Freely network ID not found in reply for postcode " + Postcode)
    return thisNetworkID

#Channel List: https://www.freely.co.uk/api/channel-list?nid=64865
def getChannelListURL(inputVariable=None):
    #Check input parameter type
    typeInputVariable = funcGlobal.getDataType(inputVariable)

    if typeInputVariable == "Numeric":
        #Network ID
        NetworkID = int(inputVariable)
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
        urlInfoChannelLists = "https://www.freely.co.uk/api/channel-list?nid=" + str(NetworkID)
    else:
        urlInfoChannelLists = None
            
    return urlInfoChannelLists

#Now/Next: https://www.freely.co.uk/api/tv-guide?nid=64865&now_next=true
def getNowNextURL(NetworkID=64865):
    #Check input parameter type
    typeInputVariable = funcGlobal.getDataType(NetworkID)

    if typeInputVariable == "Numeric":
        #Network ID
        NetworkID = int(NetworkID)
        Postcode = None
    elif typeInputVariable == "String":
        #Likely Postcode 
        Postcode = NetworkID
        NetworkID = None
    else:
        NetworkID = None
        Postcode = None

    if NetworkID is None and Postcode is not None:
        NetworkID = getNetworkID(Postcode)

    if NetworkID is not None:
        urlNowNext = "https://www.freely.co.uk/api/tv-guide?nid=" + str(NetworkID) + "&now_next=true"
    else:
        urlNowNext=None
            
    return urlNowNext

#Full Sched: https://www.freely.co.uk/api/tv-guide?nid=64865&start=1714435200
def getScheduleURL(NetworkID=64865):
    #Get/Determine Freely UK Network ID
    #Check input parameter type
    typeInputVariable = funcGlobal.getDataType(NetworkID)

    if typeInputVariable == "Numeric":
        #Network ID
        NetworkID = int(NetworkID)
        Postcode = None
    elif typeInputVariable == "String":
        #Likely Postcode 
        Postcode = NetworkID
        NetworkID = None
    else:
        NetworkID = None
        Postcode = None

    if NetworkID is None and Postcode is not None:
        NetworkID = getNetworkID(Postcode)

    #Get Timestamp for start point of schedule (ie midnight 00:00 today)
    useTimestamp = funcGlobal.getUNIXTimestamp()

    if NetworkID is not None:
        if useTimestamp is not None:
            urlSchedule = "https://www.freely.co.uk/api/tv-guide?nid=" + str(NetworkID) + "&start=" + str(useTimestamp)
        else:
            urlSchedule = None
    else:
        urlSchedule = None
            
    return urlSchedule