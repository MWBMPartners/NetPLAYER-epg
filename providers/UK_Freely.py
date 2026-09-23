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
def getNetworkID(Postcode=None):
    if Postcode is not None:
        urlGetNetworkID = "https://www.freely.co.uk/api/get-network-id?postcode=" + Postcode
        #TODO: Postcode lookup not yet implemented (needs the API response format) - see GitHub issue
        thisNetworkID = None
    else:
        thisNetworkID = defaultNetworkID
            
    return thisNetworkID

#Channel List: https://www.freely.co.uk/api/channel-list?nid=64865
def getChannelListURL(inputVariable=None):
    #Check input parameter type
    typeInputVariable = funcGlobal.getDataType(inputVariable)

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